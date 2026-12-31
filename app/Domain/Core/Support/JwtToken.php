<?php
/**
 * JwtToken — HS256 codec for the BCC API.
 *
 * Single source of truth for:
 *   - signing secret  → wp_salt('auth')
 *   - issuer (iss)    → home_url('/')
 *   - audience (aud)  → BCC_FRONTEND_ORIGIN constant (optional)
 *   - version (ver)   → TOKEN_VERSION (this file)
 *   - clock skew      → SKEW_SECONDS (60)
 *   - lifetime (exp)  → TTL_SECONDS (7 days, V1)
 *
 * Mint and verify go through the same constants — there is exactly one
 * place to change the contract. Both /auth/signup and /auth/token mint
 * via `encode()`; the BearerAuth middleware verifies via `decode()`.
 *
 * NextAuth integration:
 *   - algorithm: HS256
 *   - secret:    wp_salt('auth') value (export to env once; rotation
 *                invalidates every outstanding token, by design)
 *   - issuer:    site home URL
 *   - audience:  BCC_FRONTEND_ORIGIN value (when configured)
 *   - clock skew tolerance: 60 seconds (matches our verify path)
 *
 * Rejection on decode (returns ['ok' => false, 'error' => ...]):
 *   - structurally malformed JWT (≠ 3 parts / non-decodable b64 / non-JSON)
 *   - alg ≠ HS256 (resists "alg=none" / RSA-key-confusion attacks)
 *   - bad signature (constant-time hash_equals)
 *   - missing/invalid exp, exp + skew already past
 *   - iat in the future beyond skew
 *   - iss ≠ this site's home URL
 *   - aud ≠ configured audience (only when BCC_FRONTEND_ORIGIN is set)
 *   - ver ≠ TOKEN_VERSION
 *   - missing/zero user_id claim
 *   - (S2) issued at or before the site-wide session cut-off
 *   - (S2) any token at all while the WordPress signing keys are unsafe
 *     (SessionKeys); encode() then throws instead of minting
 *
 * @package BCC\Trust\Core\Support
 * @since V1 (2026-04, Phase 2 hardening)
 */

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class JwtToken
{
    /** Bumped on a breaking payload-schema change so old clients get rejected loudly. */
    public const TOKEN_VERSION = 1;

    public const ALGORITHM = 'HS256';

    /** Clock-skew tolerance applied to both exp and iat. */
    public const SKEW_SECONDS = 60;

    /** §V1 token lifetime — 7 days. See AuthEndpoint::JWT_TTL_SECONDS comment for the trade-off. */
    public const TTL_SECONDS = 604800;

    /**
     * Refresh grace window — how long PAST exp `decodeForRefresh()` will
     * still accept a token for re-mint. 86400s = 1 day. Bounded so that
     * a stolen post-expiry token can't be perpetually re-minted; the
     * user must re-authenticate after the grace window closes.
     *
     * The grace stacks on SKEW_SECONDS (60s). Effective survivability of
     * one "session" before forced re-login: TTL_SECONDS (7d) + this (1d)
     * = 8 days. Per-user revocation via revokeAllForUser() invalidates
     * every outstanding token regardless of grace.
     */
    public const REFRESH_GRACE_SECONDS = 86400;

    /**
     * How long one sign-in can last, however often it is renewed: 90 days
     * from the real sign-in (`auth_time`), never from the last renewal.
     * After that the member signs in again.
     *
     * continuationLifetime() owns the rule: /auth/refresh renews nothing past
     * it, and no token that continues a sign-in ends after it.
     */
    public const MAX_SESSION_SECONDS = 7776000;

    /**
     * How long a continued token lives when neither the start of its sign-in
     * nor the end of the token it follows is known.
     */
    public const UNKNOWN_SESSION_SECONDS = 3600;

    /**
     * Per-user revocation counter. Stored as wp_usermeta integer; a
     * mint embeds the current value as the `tv` claim, decode rejects
     * mismatches. Bumping the counter (via revokeAllForUser) invalidates
     * every outstanding token for that user without affecting anyone else.
     *
     * Meta missing / 0 → equivalent (cast to int) — old tokens minted
     * before this claim shipped have an absent / zero `tv` and still
     * verify cleanly until a revocation bump arms the gate.
     */
    public const TOKEN_VERSION_META_KEY = \BCC\Trust\Core\Repositories\TokenStateRepository::TOKEN_VERSION_KEY;

    public const ERR_MALFORMED     = 'jwt_malformed';
    public const ERR_BAD_ALGORITHM = 'jwt_bad_algorithm';
    public const ERR_BAD_SIGNATURE = 'jwt_bad_signature';
    public const ERR_BAD_ISSUER    = 'jwt_bad_issuer';
    public const ERR_BAD_AUDIENCE  = 'jwt_bad_audience';
    public const ERR_BAD_VERSION   = 'jwt_bad_version';
    public const ERR_EXPIRED       = 'jwt_expired';
    public const ERR_NOT_YET_VALID = 'jwt_not_yet_valid';
    public const ERR_MISSING_CLAIM = 'jwt_missing_claim';
    public const ERR_REVOKED       = 'jwt_revoked';
    /** This one token was signed out via POST /auth/logout (per-jti denylist). */
    public const ERR_LOGGED_OUT    = 'jwt_logged_out';
    /** F-282: this token was exchanged by POST /auth/refresh and its overlap has passed. */
    public const ERR_SUPERSEDED    = 'jwt_superseded';
    /**
     * F-462: the user's token state (tv, the sign-out denylist, the refresh
     * retired list) could not be READ, so whether this token was revoked,
     * signed out or retired is unknown. Refused: never "treat as empty".
     * Not the token's fault either, so callers answer 503, never a 401
     * that tells the app to sign the member out.
     */
    public const ERR_STATE_UNAVAILABLE = 'jwt_state_unavailable';
    /**
     * S2: issued at or before the site-wide session cut-off
     * (`wp bcc-trust sessions revoke-all`, cutOffAllSessions()). Internal
     * only: BearerAuth and /auth/refresh answer it like any dead token (the
     * uniform 401).
     */
    public const ERR_CUT_OFF = 'jwt_cut_off';
    /**
     * S2: the WordPress signing keys are unsafe (SessionKeys), so wp_salt()
     * may be signing with a value stored in the database. No token is
     * trusted until wp-config is fixed. Internal only, like ERR_CUT_OFF.
     */
    public const ERR_KEYS_UNSAFE = 'jwt_keys_unsafe';

    /**
     * F-253: mint the token for a REAL sign-in (password + 2FA, OAuth,
     * wallet sign-in / sign-up, email-verification sign-in). Stamps
     * `auth_time` = now: the moment this session began.
     */
    public static function encodeNewSession(int $userId, string $handle): string
    {
        return self::encode($userId, $handle, ['auth_time' => time()]);
    }

    /**
     * F-253: mint a token that CONTINUES the caller's session (refresh, and
     * the re-mints after a credential change or a wallet unlink). It keeps
     * the session's `auth_time`, so an in-session re-mint can never move
     * "when did this sign-in happen?" forward — otherwise a wallet linked
     * mid-session would count as linked before the sign-in, and could
     * confirm account changes (AccountCredentialCheck).
     *
     * @param array{started_at: int, ends_at: int} $session sessionOf() the
     *        token being continued, or presentedSession() read BEFORE any
     *        revocation; an unknown start is 0 (fails closed: no wallet
     *        predates it).
     * @return array{token: string, expires_in: int} the token and how long it lives
     */
    public static function encodeContinuation(int $userId, string $handle, array $session): array
    {
        $lifetime = self::continuationLifetime($session);

        return [
            'token'      => self::encode($userId, $handle, [
                'auth_time' => max(0, $session['started_at']),
                'exp'       => time() + $lifetime,
            ]),
            'expires_in' => $lifetime,
        ];
    }

    /**
     * Seconds a token made now lives when it continues $session: a full
     * TTL_SECONDS, cut short at MAX_SESSION_SECONDS after the sign-in; 0 once
     * that has passed.
     *
     * With an unknown start there is nothing to count from, so the new token
     * ends no later than the one it follows, or after UNKNOWN_SESSION_SECONDS
     * when that end is unknown too. /auth/refresh renews neither.
     *
     * @param array{started_at: int, ends_at: int} $session
     */
    public static function continuationLifetime(array $session): int
    {
        $end = $session['started_at'] > 0 ? $session['started_at'] + self::MAX_SESSION_SECONDS : $session['ends_at'];
        if ($end <= 0) {
            return self::UNKNOWN_SESSION_SECONDS;
        }

        return max(0, min(self::TTL_SECONDS, $end - time()));
    }

    /**
     * Encode a token for the given user + handle. Low level: app code mints
     * through encodeNewSession() or encodeContinuation(), which set
     * `auth_time` (a guard test pins that).
     *
     * @param array<string, mixed> $extraClaims optional additional payload claims.
     */
    public static function encode(int $userId, string $handle, array $extraClaims = []): string
    {
        // S2: never mint with a signing key that may live in the database.
        // The sign-in fails (500) until wp-config is fixed: fail closed.
        if (!\BCC\Trust\Core\Security\SessionKeys::wordPressKeysAreSafe()) {
            self::logUnsafeKeys();
            throw new \RuntimeException('No session token issued: the WordPress signing keys are missing, shared or the placeholder.');
        }

        $now = time();

        $header = [
            'alg' => self::ALGORITHM,
            'typ' => 'JWT',
        ];

        $payload = array_merge([
            'iss'     => self::issuer(),
            'sub'     => (string) $userId,
            'iat'     => $now,
            'exp'     => $now + self::TTL_SECONDS,
            'ver'     => self::TOKEN_VERSION,
            'jti'     => wp_generate_uuid4(),
            'tv'      => self::currentTokenVersion($userId),
            'user_id' => $userId,
            'handle'  => $handle,
        ], $extraClaims);

        // Audience is optional — only emit when BCC_FRONTEND_ORIGIN is
        // set. The first entry in the allowlist is the canonical mint
        // value (decode accepts ANY allowlisted entry, see decode()).
        $allowlist = self::audienceAllowlist();
        if ($allowlist !== []) {
            $payload['aud'] = $allowlist[0];
        }

        $headerEnc  = self::b64urlEncode((string) wp_json_encode($header));
        $payloadEnc = self::b64urlEncode((string) wp_json_encode($payload));
        $signature  = hash_hmac('sha256', $headerEnc . '.' . $payloadEnc, self::secret(), true);
        $sigEnc     = self::b64urlEncode($signature);

        return $headerEnc . '.' . $payloadEnc . '.' . $sigEnc;
    }

    /**
     * Invalidate every outstanding token for a user. Increments the
     * stored revocation counter; subsequent decodes of any pre-bump
     * token return ERR_REVOKED.
     *
     * Use cases: admin "kill all sessions" action, password change,
     * account compromise response. Cheap (single update_user_meta).
     *
     * Returns the new version number (post-increment), or NULL when the
     * write did not land (logged here): nothing was revoked, and every
     * outstanding token still works. A caller whose whole job is the
     * revocation answers 503; the others log, because their own change has
     * already been written.
     */
    public static function revokeAllForUser(int $userId): ?int
    {
        // F-462: +1 on the GUARDED read, so the version only ever rises.
        // When it is unknown, jump to one no outstanding token can carry,
        // so a revocation (a password change, a suspension, a user-lifecycle
        // hook) never fails and never goes backwards.
        $known = self::tokenVersion($userId);
        $next  = $known !== null ? $known + 1 : self::versionNoTokenCanHold();

        // update_user_meta() answers false for a failed write (and for an
        // unchanged value, which can't happen: $next is above every stored
        // version). A lost revocation must not pass for a done one.
        if (update_user_meta($userId, self::TOKEN_VERSION_META_KEY, $next) === false) {
            \BCC\Core\Log\Logger::error('[bcc-trust] token revocation write failed; tokens NOT revoked', [
                'user_id' => $userId,
            ]);
            self::countRevokeWriteFailure();
            return null;
        }
        return $next;
    }

    /**
     * F-462: a token version above every one ever issued: the current time
     * in milliseconds. Real versions are small counters, or an earlier
     * value of this, so none can equal it. tv is compared for equality only,
     * so writing it revokes every outstanding token; the next known
     * revocation counts on from it.
     */
    private static function versionNoTokenCanHold(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * S2: refuse every token issued up to now, for every member: the
     * site-wide cut-off is raised to the server's current second, and decode
     * refuses any token whose `iat` is at or before it. One write, whatever
     * the number of members; it only ever rises (TokenStateRepository::
     * raiseCutOff()). Takes no time argument on purpose: a cut-off in the
     * future could not be lowered by running it again.
     *
     * Only `wp bcc-trust sessions revoke-all` calls this (twice: first, and
     * again once its deletes are done); the runbook says who may run it.
     *
     * @return int|null the cut-off now in force, or null when it could not be
     *                  confirmed (logged): then nothing new was cut off, and
     *                  any cut-off already in force stands
     */
    public static function cutOffAllSessions(): ?int
    {
        $at = time();

        // The write, then the guarded read-back: the statement running is not
        // proof that the value reached $at.
        $inForce = \BCC\Trust\Core\Repositories\TokenStateRepository::raiseCutOff($at)
            ? \BCC\Trust\Core\Repositories\TokenStateRepository::readCutOff()
            : null;
        if ($inForce === null || $inForce < $at) {
            \BCC\Core\Log\Logger::error('[bcc-trust] session cut-off not raised to now; any cut-off already in force stands');
            return null;
        }
        return $inForce;
    }

    /** S2: the site-wide cut-off in force (0 = none), or null when it could not be read. */
    public static function sessionCutOff(): ?int
    {
        return \BCC\Trust\Core\Repositories\TokenStateRepository::readCutOff();
    }

    /** S2: log unsafe signing keys once per request, never their values. */
    private static function logUnsafeKeys(): void
    {
        static $logged = false;
        if ($logged) {
            return;
        }
        $logged = true;
        \BCC\Core\Log\Logger::error('[bcc-trust] WordPress signing keys unsafe (AUTH_KEY / AUTH_SALT missing, shared or the placeholder); session tokens refused');
    }

    /**
     * Decode + verify a token (canonical path; rejects expired tokens
     * with the standard 60-second skew window).
     *
     * Returns a tagged result so the caller branches on a single
     * predicate. PHPStan-friendly tagged-union shape:
     *
     *   success → ['ok' => true,  'payload' => array<string, mixed>]
     *   failure → ['ok' => false, 'error'   => one of ERR_*]
     *
     * @return array{ok: true, payload: array<string, mixed>}|array{ok: false, error: string, user_id?: int}
     */
    public static function decode(string $token): array
    {
        return self::decodeWithExpiryWindow($token, self::SKEW_SECONDS);
    }

    /**
     * Decode + verify a token, allowing expiration up to REFRESH_GRACE_SECONDS
     * past `exp`. Every OTHER check (signature, issuer, audience, version,
     * revocation, user_id) is still enforced canonically.
     *
     * Used exclusively by /auth/refresh to mint a fresh token from a
     * recently-expired one without forcing a full re-login. The caller
     * (AuthEndpoint::refresh) is responsible for the additional
     * "not suspended" check before re-minting.
     *
     * @return array{ok: true, payload: array<string, mixed>}|array{ok: false, error: string, user_id?: int}
     */
    public static function decodeForRefresh(string $token): array
    {
        return self::decodeWithExpiryWindow($token, self::SKEW_SECONDS + self::REFRESH_GRACE_SECONDS);
    }

    /**
     * Shared decode core. The only difference between decode() and
     * decodeForRefresh() is how far past `exp` we still accept a token.
     * Every security-critical check (algorithm, signature, issuer,
     * audience, version, revocation) is identical across both callers.
     *
     * @return array{ok: true, payload: array<string, mixed>}|array{ok: false, error: string, user_id?: int}
     */
    private static function decodeWithExpiryWindow(string $token, int $maxSecondsPastExp): array
    {
        // S2: with unsafe signing keys anyone holding a database copy could
        // sign a token, so none is trusted (before any other check).
        if (!\BCC\Trust\Core\Security\SessionKeys::wordPressKeysAreSafe()) {
            self::logUnsafeKeys();
            return ['ok' => false, 'error' => self::ERR_KEYS_UNSAFE];
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return ['ok' => false, 'error' => self::ERR_MALFORMED];
        }
        [$headerEnc, $payloadEnc, $sigEnc] = $parts;

        $headerJson  = self::b64urlDecode($headerEnc);
        $payloadJson = self::b64urlDecode($payloadEnc);
        if ($headerJson === null || $payloadJson === null) {
            return ['ok' => false, 'error' => self::ERR_MALFORMED];
        }

        $header  = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($payload)) {
            return ['ok' => false, 'error' => self::ERR_MALFORMED];
        }

        // Algorithm check FIRST — defends against "alg=none" attacks
        // and forces all tokens through the HMAC verify below.
        if (($header['alg'] ?? '') !== self::ALGORITHM) {
            return ['ok' => false, 'error' => self::ERR_BAD_ALGORITHM];
        }

        $expectedSig = hash_hmac('sha256', $headerEnc . '.' . $payloadEnc, self::secret(), true);
        $actualSig   = self::b64urlDecode($sigEnc);
        if ($actualSig === null || !hash_equals($expectedSig, $actualSig)) {
            return ['ok' => false, 'error' => self::ERR_BAD_SIGNATURE];
        }

        $now = time();

        $exp = isset($payload['exp']) ? (int) $payload['exp'] : 0;
        if ($exp <= 0) {
            return ['ok' => false, 'error' => self::ERR_MISSING_CLAIM];
        }
        // $maxSecondsPastExp is SKEW_SECONDS on the canonical decode path,
        // larger (SKEW + REFRESH_GRACE_SECONDS) when called via
        // decodeForRefresh() — the ONLY semantic difference between the
        // two public entry points.
        if ($now > $exp + $maxSecondsPastExp) {
            return ['ok' => false, 'error' => self::ERR_EXPIRED];
        }

        $iat = isset($payload['iat']) ? (int) $payload['iat'] : 0;
        if ($iat > $now + self::SKEW_SECONDS) {
            return ['ok' => false, 'error' => self::ERR_NOT_YET_VALID];
        }

        $iss = (string) ($payload['iss'] ?? '');
        if ($iss !== self::issuer()) {
            return ['ok' => false, 'error' => self::ERR_BAD_ISSUER];
        }

        // Audience: only check when this site has one configured.
        // Multi-origin allowlist support — the token's `aud` must
        // EXACTLY match one of the configured entries (no substring,
        // no wildcard). Tokens minted before BCC_FRONTEND_ORIGIN was
        // set lack the aud claim and remain valid until then.
        $allowlist = self::audienceAllowlist();
        if ($allowlist !== []) {
            $tokenAud = (string) ($payload['aud'] ?? '');
            if (!in_array($tokenAud, $allowlist, true)) {
                return ['ok' => false, 'error' => self::ERR_BAD_AUDIENCE];
            }
        }

        $ver = isset($payload['ver']) ? (int) $payload['ver'] : 0;
        if ($ver !== self::TOKEN_VERSION) {
            return ['ok' => false, 'error' => self::ERR_BAD_VERSION];
        }

        $userId = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;
        if ($userId <= 0) {
            return ['ok' => false, 'error' => self::ERR_MISSING_CLAIM];
        }

        // F-462: tv, the denylist and the retired list in ONE guarded read
        // (TokenStateRepository), never through the meta cache, which holds
        // an EMPTY array after a failed SELECT and so would read as "never
        // revoked, never signed out". Unknown state refuses the token.
        $state = self::state($userId);
        if ($state === null) {
            return ['ok' => false, 'error' => self::ERR_STATE_UNAVAILABLE, 'user_id' => $userId];
        }

        // Per-user revocation gate. A bumped bcc_token_version on the
        // user's wp_usermeta invalidates every token minted before the
        // bump. Default 0 on both sides (token claim absent, meta unset)
        // means existing tokens remain valid until first revocation.
        $tokenTv   = isset($payload['tv']) ? (int) $payload['tv'] : 0;
        if ($tokenTv !== $state['tv']) {
            // The user id rides along (signature, issuer, audience and
            // version are already verified at this point) so /auth/refresh
            // can say WHY: a suspension revokes every token (F-119), and
            // the member must be told to sign in again read-only (F-305).
            return ['ok' => false, 'error' => self::ERR_REVOKED, 'user_id' => $userId];
        }

        // S2: the site-wide cut-off (`wp bcc-trust sessions revoke-all`).
        // Every token issued AT or before it is refused, whoever it belongs
        // to: a token minted in the very second of the revoke must not
        // survive it (a sign-in in that second just signs in again). Read by
        // the same guarded query as tv; 0 = no cut-off. After the tv check,
        // so a suspended member's revoked token still answers ERR_REVOKED
        // (F-305's notice on /auth/refresh).
        if ($state['cut_off'] > 0 && $iat <= $state['cut_off']) {
            return ['ok' => false, 'error' => self::ERR_CUT_OFF];
        }

        // Single-token logout (F-120): a token signed out via POST
        // /auth/logout is denylisted by its jti until it could no longer be
        // used anyway (exp + skew + refresh grace). Checked here — the path
        // both decode() and decodeForRefresh() share — so a logged-out token
        // can neither authenticate nor be refreshed.
        // The denylist lives in the user's own meta, read by the same guarded
        // query as tv above, so this check costs no extra query.
        $jti = (string) ($payload['jti'] ?? '');
        if ($jti !== '' && self::isLoggedOut($state['denylist'], $jti)) {
            return ['ok' => false, 'error' => self::ERR_LOGGED_OUT];
        }
        // F-282: a token exchanged by /auth/refresh dies once its overlap
        // has passed (same read, no extra query).
        if ($jti !== '' && self::isSuperseded($state['retired'], $jti)) {
            return ['ok' => false, 'error' => self::ERR_SUPERSEDED];
        }

        return ['ok' => true, 'payload' => $payload];
    }

    /**
     * When the session behind this token began: the `auth_time` claim, set
     * at a real sign-in and kept by every in-session re-mint (F-253). Unlike
     * `iat` it can't be moved forward by refreshing or re-minting, so "was
     * this wallet linked before this sign-in?" can't be laundered.
     *
     * A token without the claim (minted before it existed) answers 0, NOT its
     * `iat`: a pre-claim refresh re-minted `iat` = now, so it could postdate
     * a wallet linked mid-session. 0 fails closed — no wallet predates it —
     * and a wallet-only member simply signs in once after the deploy.
     *
     * @param array<string, mixed> $payload
     */
    public static function sessionStartedAt(array $payload): int
    {
        return (int) ($payload['auth_time'] ?? 0);
    }

    /**
     * What encodeContinuation() needs to know of the token it continues.
     *
     * @param array<string, mixed> $payload
     * @return array{started_at: int, ends_at: int} when its sign-in began (0 = unknown) and when the token ends
     */
    public static function sessionOf(array $payload): array
    {
        return ['started_at' => self::sessionStartedAt($payload), 'ends_at' => (int) ($payload['exp'] ?? 0)];
    }

    /**
     * sessionOf() the bearer token PRESENTED with this request, if it is a
     * valid token for $userId; else 0 for both. Read it BEFORE
     * revokeAllForUser() (which would make the presented token fail decode)
     * and pass it to encodeContinuation().
     *
     * @return array{started_at: int, ends_at: int}
     */
    public static function presentedSession(int $userId): array
    {
        $token   = BearerAuth::readBearerToken();
        $decoded = $token === null ? null : self::decode($token);
        if ($decoded === null || $decoded['ok'] !== true || (int) ($decoded['payload']['user_id'] ?? 0) !== $userId) {
            return ['started_at' => 0, 'ends_at' => 0];
        }
        return self::sessionOf($decoded['payload']);
    }

    /** When the sign-in behind the presented token began, or 0 ({@see presentedSession()}). */
    public static function presentedSessionStartedAt(int $userId): int
    {
        return self::presentedSession($userId)['started_at'];
    }

    /** User-meta key holding the user's single-token-logout denylist. */
    public const DENYLIST_META_KEY = \BCC\Trust\Core\Repositories\TokenStateRepository::DENYLIST_KEY;

    /** Most entries kept per user (oldest-expiring dropped beyond it). */
    public const DENYLIST_MAX_ENTRIES = 100;

    /**
     * Sign out ONE token (F-120): denylist its jti for as long as the token
     * could otherwise still be used — until exp, plus the decode skew, plus
     * the refresh grace window (decodeForRefresh accepts a token that long
     * past exp). Other tokens of the same user are unaffected; for "every
     * device" use revokeAllForUser(). No-op without a jti or user id.
     *
     * Stored as user meta `{ sha256(jti)[0..40] => until_ts }`, pruned of
     * expired entries on every write and capped at DENYLIST_MAX_ENTRIES.
     *
     * F-462: returns false, and writes NOTHING, when the current list cannot
     * be read: the write would replace the whole list. Also false when the
     * write itself did not land (writeList()).
     *
     * @param array<string, mixed> $payload a payload returned by decode()/decodeForRefresh()
     * @return bool true when the token is signed out (or there was nothing to do)
     */
    public static function logOut(array $payload): bool
    {
        $jti    = (string) ($payload['jti'] ?? '');
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($jti === '' || $userId <= 0) {
            return true;
        }

        // Read-modify-write: serialise per user so two concurrent logouts
        // cannot each read the old list and drop the other's entry. If the
        // lock cannot be had (contended past the wait, or the driver errored)
        // the write still happens — logout is best-effort and must never fail
        // — and only that narrow lost-update race remains.
        $lockKey = self::DENYLIST_LOCK_PREFIX . $userId;
        $locked  = \BCC\Core\DB\AdvisoryLock::acquire($lockKey, self::DENYLIST_LOCK_WAIT);
        if (!$locked) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] jwt denylist written without lock', ['user_id' => $userId]);
        }

        try {
            // Re-read under the lock: this request's meta cache may predate a
            // concurrent writer's update.
            wp_cache_delete($userId, 'user_meta');

            $state = self::state($userId);
            if ($state === null) {
                return false;
            }

            $now  = time();
            $list = $state['denylist'];
            foreach ($list as $hash => $until) {
                if ($until < $now) {
                    unset($list[$hash]);
                }
            }
            $list[self::denylistHash($jti)] = $now + self::denylistTtl((int) ($payload['exp'] ?? 0));
            if (count($list) > self::DENYLIST_MAX_ENTRIES) {
                asort($list);
                $list = array_slice($list, -self::DENYLIST_MAX_ENTRIES, null, true);
            }

            return self::writeList($userId, self::DENYLIST_META_KEY, $list, $state['denylist']);
        } finally {
            if ($locked) {
                \BCC\Core\DB\AdvisoryLock::release($lockKey);
            }
        }
    }

    /** User-meta key holding tokens retired by a refresh (F-282). */
    public const RETIRED_META_KEY = \BCC\Trust\Core\Repositories\TokenStateRepository::RETIRED_KEY;

    /**
     * How long a refreshed token keeps working after the refresh (F-282).
     * Long enough for every tab and in-flight request of the same session to
     * pick up the new token (the frontend signs the member out when a
     * refresh is refused), short enough that a copied token stops being a
     * standing credential.
     */
    public const REFRESH_OVERLAP_SECONDS = 120;

    /**
     * F-282: retire a token that POST /auth/refresh has just exchanged for a
     * new one. It keeps working for REFRESH_OVERLAP_SECONDS, then fails every
     * check — authentication, refresh and GET /auth/session — with
     * ERR_SUPERSEDED, until it could no longer have been used anyway (the
     * same horizon as logOut()). Before this, a refresh left the old token
     * live: a copy taken before the refresh, or the one a sign-out had not
     * reached, stayed usable for up to 7 days plus another day of refresh.
     *
     * The FIRST retirement wins: refreshing the same token again during its
     * overlap mints another token but never pushes the cutoff later, so a
     * copied token can't be kept alive by refreshing it in a loop.
     *
     * Same per-user lock and pruning as logOut(); best-effort like it.
     *
     * F-462: returns false, and writes NOTHING, when the current list cannot
     * be read (the write would replace the whole list), or when the
     * write itself did not land (writeList()). The refresh then mints nothing.
     *
     * @param array<string, mixed> $payload a payload returned by decodeForRefresh()
     * @return bool true when the token is retired (or there was nothing to do)
     */
    public static function retireAfterRefresh(array $payload): bool
    {
        $jti    = (string) ($payload['jti'] ?? '');
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($jti === '' || $userId <= 0) {
            return true;
        }

        $lockKey = self::DENYLIST_LOCK_PREFIX . $userId;
        $locked  = \BCC\Core\DB\AdvisoryLock::acquire($lockKey, self::DENYLIST_LOCK_WAIT);
        if (!$locked) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] jwt retire-list written without lock', ['user_id' => $userId]);
        }

        try {
            wp_cache_delete($userId, 'user_meta');

            $state = self::state($userId);
            if ($state === null) {
                return false;
            }

            $now  = time();
            $list = $state['retired'];
            foreach ($list as $hash => $entry) {
                if ($entry['until'] < $now) {
                    unset($list[$hash]);
                }
            }
            $hash = self::denylistHash($jti);
            if (!isset($list[$hash])) {
                $list[$hash] = [
                    'from'  => $now + self::REFRESH_OVERLAP_SECONDS,
                    'until' => $now + self::denylistTtl((int) ($payload['exp'] ?? 0)),
                ];
            }
            if (count($list) > self::DENYLIST_MAX_ENTRIES) {
                uasort($list, static fn (array $a, array $b): int => $a['until'] <=> $b['until']);
                $list = array_slice($list, -self::DENYLIST_MAX_ENTRIES, null, true);
            }

            return self::writeList($userId, self::RETIRED_META_KEY, $list, $state['retired']);
        } finally {
            if ($locked) {
                \BCC\Core\DB\AdvisoryLock::release($lockKey);
            }
        }
    }

    /** @param array<string, array{from: int, until: int}> $retired */
    private static function isSuperseded(array $retired, string $jti): bool
    {
        $entry = $retired[self::denylistHash($jti)] ?? null;
        if ($entry === null) {
            return false;
        }
        $now = time();
        return $entry['from'] <= $now && $now <= $entry['until'];
    }

    /**
     * The union of every stored retired list (TokenStateRepository returns
     * one per row, duplicates included). A token in two of them is retired
     * over the widest window: the earliest `from`, the latest `until`.
     *
     * @param list<mixed> $raws each stored retired list, as read
     * @return array<string, array{from: int, until: int}>
     */
    private static function retiredFrom(array $raws): array
    {
        $out = [];
        foreach ($raws as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            foreach ($raw as $hash => $entry) {
                if (!is_array($entry) || !isset($entry['from'], $entry['until'])) {
                    continue;
                }
                $hash  = (string) $hash;
                $from  = (int) $entry['from'];
                $until = (int) $entry['until'];
                if (isset($out[$hash])) {
                    $from  = min($from, $out[$hash]['from']);
                    $until = max($until, $out[$hash]['until']);
                }
                $out[$hash] = ['from' => $from, 'until' => $until];
            }
        }
        return $out;
    }

    /**
     * Store a sign-out or retired list, and say whether it is stored.
     *
     * update_user_meta() answers false both for a failed write and for an
     * unchanged value, so an unchanged list is not written at all (true:
     * nothing to record). Any other false is a write that did not land:
     * logged, and false, so the caller never claims a sign-out or a
     * retirement that is not there.
     *
     * Writing updates EVERY row of the key, so it also folds a duplicate row
     * (see TokenStateRepository) back into one value.
     *
     * @param array<string, mixed> $list the list to store
     * @param array<string, mixed> $read the list as read before the change
     */
    private static function writeList(int $userId, string $metaKey, array $list, array $read): bool
    {
        if ($list === $read) {
            return true;
        }
        if (update_user_meta($userId, $metaKey, $list) === false) {
            \BCC\Core\Log\Logger::error('[bcc-trust] jwt list write failed; not recorded', [
                'user_id'  => $userId,
                'meta_key' => $metaKey,
            ]);
            self::countRevokeWriteFailure();
            return false;
        }
        return true;
    }

    /**
     * A token revocation write that did not land, counted as well as logged
     * (`auth_token` / `revoke_write_failed`): the revoke-all version bump, a
     * sign-out's denylist entry, or a refresh's retired-list entry. Steady
     * state zero.
     */
    private static function countRevokeWriteFailure(): void
    {
        if (class_exists(\BCC\Core\Observability\DegradationMetrics::class)) {
            \BCC\Core\Observability\DegradationMetrics::record('auth_token', 'revoke_write_failed');
        }
    }

    private const DENYLIST_LOCK_PREFIX = 'bcc_jwt_deny_';

    /** Seconds logOut() waits for the per-user denylist lock. */
    private const DENYLIST_LOCK_WAIT = 2;

    /** Seconds a logged-out jti must stay denylisted. Always ≥ 1. */
    public static function denylistTtl(int $exp): int
    {
        return max(1, $exp - time() + self::SKEW_SECONDS + self::REFRESH_GRACE_SECONDS);
    }

    /** @param array<string, int> $denylist */
    private static function isLoggedOut(array $denylist, string $jti): bool
    {
        $until = $denylist[self::denylistHash($jti)] ?? null;
        return $until !== null && $until >= time();
    }

    /**
     * The union of every stored denylist (TokenStateRepository returns one
     * per row, duplicates included). A token in two of them stays signed out
     * until the later `until`.
     *
     * @param list<mixed> $raws each stored denylist, as read
     * @return array<string, int>
     */
    private static function denylistFrom(array $raws): array
    {
        $out = [];
        foreach ($raws as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            foreach ($raw as $hash => $until) {
                $hash       = (string) $hash;
                $out[$hash] = max((int) $until, $out[$hash] ?? PHP_INT_MIN);
            }
        }
        return $out;
    }

    /**
     * F-462: the user's token state from ONE guarded read
     * (TokenStateRepository), or null when it could not be read. Never
     * get_user_meta(): its cache answers "empty" after a failed SELECT.
     *
     * @return array{tv: int, denylist: array<string, int>, retired: array<string, array{from: int, until: int}>, cut_off: int}|null
     */
    private static function state(int $userId): ?array
    {
        $raw = \BCC\Trust\Core\Repositories\TokenStateRepository::read($userId);
        if ($raw === null) {
            \BCC\Core\Log\Logger::error('[bcc-trust] token state read failed; token refused', ['user_id' => $userId]);
            return null;
        }

        return [
            'tv'       => $raw['tv'],
            'denylist' => self::denylistFrom($raw['denylist']),
            'retired'  => self::retiredFrom($raw['retired']),
            'cut_off'  => $raw['cut_off'],
        ];
    }

    private static function denylistHash(string $jti): string
    {
        return substr(hash('sha256', $jti), 0, 40);
    }

    /**
     * Read the user's revocation counter as int, for MINTING. Missing
     * meta → 0. Public for F-294: the oauth-complete replay marker records
     * it (the replay itself checks tokenVersion()).
     */
    public static function currentTokenVersion(int $userId): int
    {
        // F-462: the guarded read when it works. Only MINTS read this
        // (encode()'s `tv` claim, the OAuth replay marker), so when that read
        // fails the meta cache's answer is used: a token minted with a wrong
        // tv just fails decode, which reads the database. A CHECK must use
        // tokenVersion() and refuse on null.
        return self::tokenVersion($userId) ?? (int) get_user_meta($userId, self::TOKEN_VERSION_META_KEY, true);
    }

    /**
     * F-462: the user's token version from the guarded database read, or
     * null when it could not be read. For checks, which must refuse on null.
     */
    public static function tokenVersion(int $userId): ?int
    {
        $state = self::state($userId);

        return $state === null ? null : $state['tv'];
    }

    private static function secret(): string
    {
        return wp_salt('auth');
    }

    private static function issuer(): string
    {
        return home_url('/');
    }

    /**
     * Audience allowlist resolved from BCC_FRONTEND_ORIGIN.
     *
     * - undefined / empty → returns []; aud is omitted from minted
     *   tokens and not checked on decode.
     * - single origin     → returns [origin].
     * - comma-separated   → returns every EXACT origin, in order.
     *
     * Encode uses the FIRST entry as the canonical mint value.
     * Decode accepts any entry via in_array (exact-string match — no
     * substring, no wildcard). This handles the common multi-tenant
     * case (one backend serves both prod-frontend AND staging) without
     * weakening the equality check.
     *
     * `regex:` preview patterns are excluded by FrontendOrigin: an
     * audience must be a concrete origin, and a raw pattern minted into
     * `aud` would validate only until the pattern is removed from the
     * allowlist — then every outstanding token fails at once, long after
     * the change that caused it.
     *
     * @return list<string>
     */
    private static function audienceAllowlist(): array
    {
        return FrontendOrigin::exactOrigins();
    }

    /** RFC 7515 §2 base64url (no padding). */
    private static function b64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** RFC 7515 §2 base64url decode. Returns null when input isn't valid base64url. */
    private static function b64urlDecode(string $data): ?string
    {
        $b64 = strtr($data, '-_', '+/');
        $remainder = strlen($b64) % 4;
        if ($remainder !== 0) {
            $b64 .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode($b64, true);
        return $decoded === false ? null : $decoded;
    }
}
