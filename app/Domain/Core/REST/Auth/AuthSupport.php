<?php
/**
 * AuthSupport — shared statics + constants for the /auth/* controllers.
 *
 * Split out of the monolithic AuthEndpoint (Phase 11 architecture split
 * #3 of 4). This is a PURELY STRUCTURAL home for the helpers and
 * constants that the per-family Auth controllers
 * (WalletAuthController, PasswordAuthController, EmailVerificationController,
 * TwoFactorController, OAuthController, SessionController) share.
 *
 * Every method here is the VERBATIM body of a former `private static`
 * helper on AuthEndpoint, converted to `public static` so the controllers
 * can call it. Every constant here is a former AuthEndpoint constant,
 * promoted to `public const`. NO logic, key string, TTL, or namespace was
 * changed in the move — in-flight tokens + the API contract depend on the
 * transient/usermeta key strings being byte-identical.
 *
 * @package BCC\Trust\Core\REST\Auth
 * @since V1 (Phase 11 split — 2026-06)
 */

namespace BCC\Trust\Core\REST\Auth;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\OAuthIdentityRepository;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\AuthMailer;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Services\PendingEmailService;
use BCC\Trust\Core\Services\UserViewService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FrontendRedirect;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Core\Support\ReservedWords;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

final class AuthSupport
{
    public const ROUTE_NAMESPACE = 'bcc/v1';
    private const SIGNUP_ELIGIBILITY_TTL_SECONDS = 20 * 60;
    private const SIGNUP_ELIGIBILITY_PURPOSE = 'bcc-signup-eligibility-v1|';

    /** Null means the answer is not a real, non-future UTC calendar date. */
    public static function signupAgeEligible(mixed $birthDate, ?int $now = null): ?bool
    {
        if (!is_string($birthDate)
            || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $birthDate, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || $birthDate > gmdate('Y-m-d', $now)
        ) {
            return null;
        }

        $cutoff = sprintf('%04d-%s', (int) gmdate('Y', $now) - 18, gmdate('m-d', $now));
        return $birthDate <= $cutoff;
    }

    /** Carry eligibility across a signup flow without saving the age answer. */
    public static function issueSignupEligibilityToken(): ?string
    {
        $salt = wp_salt('auth');
        if ($salt === '') {
            return null;
        }

        try {
            $payload = (time() + self::SIGNUP_ELIGIBILITY_TTL_SECONDS) . '.' . self::generateVerifyToken();
        } catch (\Random\RandomException) {
            return null;
        }

        return $payload . '.' . hash_hmac('sha256', self::SIGNUP_ELIGIBILITY_PURPOSE . $payload, $salt);
    }

    public static function requireSignupEligibility(WP_REST_Request $request): ?WP_REST_Response
    {
        $params = $request->get_json_params();
        $token = is_array($params) ? ($params['eligibility_token'] ?? null) : null;
        if (is_string($token)
            && preg_match('/\A([0-9]{1,11})\.([0-9a-f]{64})\.([0-9a-f]{64})\z/', $token, $parts) === 1
            && (int) $parts[1] > time()
        ) {
            $salt = wp_salt('auth');
            if ($salt !== '' && hash_equals(
                hash_hmac('sha256', self::SIGNUP_ELIGIBILITY_PURPOSE . $parts[1] . '.' . $parts[2], $salt),
                $parts[3],
            )) {
                return null;
            }
        }

        $response = ApiResponse::error('age_eligibility_required', 'Confirm your eligibility to continue.', 403);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Hygiene gate for a user-supplied PUBLIC display name
     * (owner-directed 2026-08-06). Returns '' — which every signup path
     * treats as "fall back to the handle" — when the candidate would
     * leak non-public identity onto public surfaces:
     *   - email-shaped values (any '@'): the observed leak class came
     *     from WP-native account creation defaulting display_name to an
     *     email login, and OAuth providers can return the email as the
     *     "name";
     *   - internal-login-shaped values ('u_' prefix, §B3): the login is
     *     internal by design and must never render publicly.
     * And when it holds a word that says "staff" (ReservedWords), unless
     * $mayUseReservedWords: a new account never is staff, and the profile
     * PATCH decides that itself, with an answer of its own.
     *
     * Pure static (unit-tested). Callers sanitize/trim before or after;
     * this only decides accept-vs-fallback.
     */
    public static function sanitizePublicDisplayName(string $name, bool $mayUseReservedWords = false): string
    {
        $name = trim($name);
        if ($name === '' || str_contains($name, '@') || str_starts_with($name, 'u_')) {
            return '';
        }
        if (!$mayUseReservedWords && ReservedWords::inName($name)) {
            return '';
        }
        return $name;
    }

    /** Per-user-per-minute throttle (matches AJAX `wallet_challenge` budget). */
    public const NONCE_RATE_LIMIT = 10;
    /** Per-user-per-minute throttle (matches AJAX `wallet_verify` budget). */
    public const VERIFY_RATE_LIMIT = 5;
    /** Anon-IP-keyed throttle for signup. Throttle::allow buckets by IP for unauthed requests. */
    public const SIGNUP_RATE_LIMIT = 5;
    /**
     * Anon per-NETWORK (IPv4 /24, IPv6 /48) throttle for login, per minute.
     * F-290: was 5, which a shared office / campus / carrier NAT exhausted
     * between unrelated members. Guessing against one account is bounded
     * by the per-identifier buckets (LOGIN_ACCOUNT_*), not by this.
     */
    public const LOGIN_RATE_LIMIT = 20;
    /**
     * Per-identifier and per-account login throttles (defense-in-depth vs
     * brute force against ONE account, which the per-IP `login` bucket
     * can't see), both over LOGIN_ACCOUNT_RATE_WINDOW and counted before the
     * bcrypt compare.
     *
     * F-281: the budget used to be one account-wide bucket per typed
     * identifier, so anyone who knew a public handle could keep its owner
     * locked out of password sign-in (about 1.4 requests a minute, under the
     * per-IP limit). Now:
     *   - LOGIN_ACCOUNT_RATE_LIMIT per (normalized TYPED identifier, client
     *     network: IPv4 /24, IPv6 /48). A stranger elsewhere exhausts only
     *     their own network's budget.
     *   - LOGIN_ACCOUNT_GLOBAL_RATE_LIMIT per normalized TYPED identifier
     *     across all networks — the cap on a guess spread over many
     *     networks. The handle and the email each get it, so one account's
     *     total is about twice this. Networks the account has SIGNED IN from
     *     lately (TRUSTED_LOGIN_NETWORKS_*) skip it, so even a botnet that
     *     hits the ceiling can't lock the owner out at home.
     *
     * ⚠ Both buckets are keyed on what was TYPED, never on the account it
     * resolves to — do not "simplify" this. A bucket shared by the handle
     * and the email is an enumeration oracle: exhaust it through the public
     * handle, then one attempt with a guessed email answers 429 if the email
     * is that account's and 401 if not. (The first fix keyed only the
     * network bucket on the typed text; review found the same probe on the
     * account-wide ceiling, across ~10 networks.) With both keyed on the
     * typed text, a guessed email answers exactly like an unknown one.
     * A legitimate member never makes 20 attempts in 15 minutes.
     */
    public const LOGIN_ACCOUNT_RATE_LIMIT        = 20;
    public const LOGIN_ACCOUNT_GLOBAL_RATE_LIMIT = 100;
    public const LOGIN_ACCOUNT_RATE_WINDOW       = 900;

    /** User meta: { sha256(network) => last successful sign-in } (F-281). */
    public const META_TRUSTED_LOGIN_NETWORKS = 'bcc_login_trusted_networks';
    public const TRUSTED_LOGIN_NETWORKS_MAX  = 10;
    public const TRUSTED_LOGIN_NETWORKS_TTL  = 30 * 86400;

    /**
     * F-290: Throttle::release() — give back a slot an auth route charged
     * for a request a LATER bucket refused. Feature-
     * detected: an older bcc-core without release() just leaves the slot
     * counted, the safe direction.
     */
    public static function releaseThrottle(string $action, int $window, ?string $key = null): void
    {
        // @phpstan-ignore function.alreadyNarrowedType (an older bcc-core may be deployed alongside)
        if (method_exists(\BCC\Core\Security\Throttle::class, 'release')) {
            \BCC\Core\Security\Throttle::release($action, $window, $key);
        }
    }

    /** The caller's network for login throttling: IPv4 /24, IPv6 /48. */
    public static function loginNetwork(): string
    {
        return \BCC\Trust\Core\Security\RateLimiter::normalizeIpToSubnet(\BCC\Core\Security\Throttle::clientIp());
    }

    /**
     * F-281: remember the caller's network as one this account signs in
     * from. Call ONLY on a completed password sign-in (after the second
     * factor). Keeps the latest TRUSTED_LOGIN_NETWORKS_MAX, drops entries
     * older than TRUSTED_LOGIN_NETWORKS_TTL. Best-effort: never fails a
     * sign-in.
     */
    public static function recordTrustedLoginNetwork(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $now  = time();
            $list = self::trustedLoginNetworks($userId);
            $list[hash('sha256', self::loginNetwork())] = $now;
            $list = array_filter($list, static fn (int $ts): bool => $ts >= $now - self::TRUSTED_LOGIN_NETWORKS_TTL);
            arsort($list);
            update_user_meta($userId, self::META_TRUSTED_LOGIN_NETWORKS, array_slice($list, 0, self::TRUSTED_LOGIN_NETWORKS_MAX, true));
        } catch (\Throwable $e) {
            // The sign-in already succeeded; losing the record only means
            // this network keeps counting against the ceiling.
            \BCC\Core\Log\Logger::warning('[bcc-trust] trusted login network not recorded', [
                'user_id'   => $userId,
                'exception' => get_class($e),
                'code'      => $e->getCode(),
            ]);
        }
    }

    /** Has this account signed in from $network within the TTL? */
    public static function isTrustedLoginNetwork(int $userId, string $network): bool
    {
        $ts = self::trustedLoginNetworks($userId)[hash('sha256', $network)] ?? null;
        return $ts !== null && $ts >= time() - self::TRUSTED_LOGIN_NETWORKS_TTL;
    }

    /** @return array<string, int> */
    private static function trustedLoginNetworks(int $userId): array
    {
        $raw = get_user_meta($userId, self::META_TRUSTED_LOGIN_NETWORKS, true);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $hash => $ts) {
            $out[(string) $hash] = (int) $ts;
        }
        return $out;
    }
    /** Anon-IP-keyed throttle for the public wallet-nonce route. Same budget as the authed nonce. */
    public const WALLET_NONCE_RATE_LIMIT = 10;
    /** Per-WALLET (chain + address) throttle for wallet-login, per minute (F-123; was per IP). */
    public const WALLET_LOGIN_RATE_LIMIT = 5;
    /** Anon-IP-keyed throttle for wallet-signup. Sibling of /auth/signup. */
    public const WALLET_SIGNUP_RATE_LIMIT = 5;
    /**
     * IP-keyed (unauthed) + per-user (authed) throttle for /auth/refresh.
     * Refresh is the mobile-survivability silent-retry path on 401; a
     * misbehaving client can hammer it with stale tokens. Keep the
     * ceiling low enough that brute-force replay attempts against
     * an expired-token + grace window are throttled.
     */
    public const REFRESH_RATE_LIMIT = 30;
    /**
     * F-290 (user-approved numbers): the anonymous auth throttles used to be
     * ONE small bucket per network (IPv4 /24, IPv6 /48), so a shared office,
     * campus or carrier NAT exhausted it between unrelated members. Each now
     * has an office-scale per-network budget, and the mail-sending routes
     * add per-ADDRESS budgets (allowMailToAddress): a tight one per
     * (address, network), and a looser one per address across all networks
     * that the account's recently signed-in networks skip — so nobody
     * elsewhere can use up the owner's own reset or verification mail, and
     * a single inbox still can't be bombed. Keys hash the normalized email;
     * for an address with no account the path is the same as for an
     * untrusted network (no enumeration oracle).
     */
    /** /auth/forgot-password, per network per hour. */
    public const FORGOT_PASSWORD_RATE_LIMIT = 20;
    /** /auth/forgot-password, per (email address, network) per hour (typo, mail didn't arrive, once more). */
    public const FORGOT_PASSWORD_EMAIL_RATE_LIMIT = 3;
    /** /auth/forgot-password, per email address per hour across networks; the account's trusted networks skip it. */
    public const FORGOT_PASSWORD_EMAIL_GLOBAL_RATE_LIMIT = 10;
    /**
     * /auth/reset-password, per network per hour. WP reset keys are ~20
     * random chars and single-use, so this is abuse insurance, not a
     * brute-force budget.
     */
    public const RESET_PASSWORD_RATE_LIMIT = 30;
    /**
     * /auth/verify-email, per network per hour. Guessing is bounded by the
     * per-code cap (VERIFY_EMAIL_MAX_FAILURES, then the code burns).
     */
    public const VERIFY_EMAIL_RATE_LIMIT = 30;
    /** /auth/resend-verification, per network per hour. */
    public const RESEND_VERIFICATION_RATE_LIMIT = 20;
    /** /auth/resend-verification, per (email address, network) per hour. */
    public const RESEND_VERIFICATION_EMAIL_RATE_LIMIT = 3;
    /** /auth/resend-verification, per email address per hour across networks; the account's trusted networks skip it. */
    public const RESEND_VERIFICATION_EMAIL_GLOBAL_RATE_LIMIT = 10;

    /** F-290: the per-address throttle key — normalized, hashed, existence-blind. */
    public static function emailThrottleKey(string $action, string $email): string
    {
        return 'bcc_throttle_' . $action . '_email_' . hash('sha256', strtolower(trim($email)));
    }

    /**
     * F-290: may a mail-sending auth route (forgot-password, resend
     * verification) send to $email for this caller? Call after the email is
     * validated and BEFORE the route acts on the account.
     *
     *   1. $perNetwork per (address, caller's network) per hour — the tight
     *      cap; a stranger elsewhere spends only their own share.
     *   2. $global per address per hour across all networks — the anti-bomb
     *      cap. Networks the account recently completed a sign-in from
     *      (F-281's trusted networks) skip it, so a stranger who exhausts it
     *      can't block the owner's own reset or verification mail at home.
     *      An address with no account has no trusted networks: it takes the
     *      exact path an untrusted network does, so a 429 says nothing about
     *      whether an account exists.
     */
    public static function allowMailToAddress(string $action, string $email, int $perNetwork, int $global): bool
    {
        $network = self::loginNetwork();
        if (!\BCC\Core\Security\Throttle::allow(
            $action . '_email_net',
            $perNetwork,
            3600,
            self::emailThrottleKey($action, $email) . '_net_' . hash('sha256', $network)
        )) {
            return false;
        }

        $user = get_user_by('email', $email);
        if ($user instanceof \WP_User && self::isTrustedLoginNetwork((int) $user->ID, $network)) {
            return true;
        }

        return \BCC\Core\Security\Throttle::allow(
            $action . '_email',
            $global,
            3600,
            self::emailThrottleKey($action, $email)
        );
    }
    /** Anon-IP-keyed (per-minute) throttle for /auth/2fa/verify. */
    public const TWO_FA_VERIFY_RATE_LIMIT = 10;
    /** Anon-IP-keyed (per-minute) throttle for /auth/2fa/resend. */
    public const TWO_FA_RESEND_RATE_LIMIT = 3;
    /** 2FA OTP transient TTL: 5 minutes. */
    public const TWO_FA_OTP_TTL = 300;
    /** 2FA challenge-token transient TTL: 10 minutes. */
    public const TWO_FA_CHALLENGE_TTL = 600;

    /**
     * Wrong 2FA codes allowed per (user, challenge) before the OTP and the
     * challenge are burned and the user must sign in again (F-124). The
     * per-IP TWO_FA_VERIFY_RATE_LIMIT alone did not bound an attacker who
     * spreads guesses across addresses.
     */
    public const TWO_FA_MAX_FAILURES = 5;

    /**
     * Absolute 2FA challenge lifetime (F-292): a resend may re-arm a live
     * challenge for one more code lifetime (TWO_FA_OTP_TTL), but never once
     * the challenge is older than this. So a challenge lives at most
     * TWO_FA_CHALLENGE_MAX_AGE + TWO_FA_OTP_TTL (35 min), however many
     * resends happen.
     */
    public const TWO_FA_CHALLENGE_MAX_AGE = 1800;

    /**
     * Window for the two per-(user, challenge) wrong-code buckets (F-292).
     *
     * ⚠ Must be MUCH longer than a challenge's whole possible life, not
     * merely equal to it. Throttle is a SLIDING window: a guess's weight
     * decays linearly over the window after its bucket ends, so with a
     * window equal to the lifetime, guesses made early could fade out
     * while resends kept the challenge alive, and the 5-per-challenge cap
     * would slowly refill. With 6 h against a ≤ 35 min life, the most
     * TWO_FA_MAX_FAILURES guesses can fade in total is 5 × 35/360 ≈ 0.49
     * of one guess, so the cap stays exact. The bucket keys include the
     * challenge, so a long window costs nothing elsewhere.
     */
    public const TWO_FA_ATTEMPT_WINDOW = 21600;
    /** Per-PROVIDER-IDENTITY (provider + provider_id) throttle for /auth/oauth, per minute (F-131; was per IP). */
    public const OAUTH_LOGIN_RATE_LIMIT = 10;

    /**
     * Route-wide ceilings (per 60 s) for the two sign-in routes the frontend
     * calls SERVER-SIDE (F-123 / F-131). Their per-identity buckets replace
     * the per-IP ones: every call arrives from the BFF's single egress IP, so
     * a per-IP bucket was one shared bucket — anyone could lock every user
     * out. The ceiling bounds total load; it is set well above peak sign-ins.
     */
    public const WALLET_LOGIN_GLOBAL_LIMIT = 300;
    public const OAUTH_LOGIN_GLOBAL_LIMIT  = 300;

    /**
     * Wallet-login: at most this many signature checks per live sign-in
     * challenge. The MAX-th bad signature deletes the challenge, so the next
     * /auth/wallet-nonce issues a fresh one. Bad signatures no longer spend
     * the per-wallet bucket or the route ceiling (they would let anyone lock
     * a wallet, or every wallet, out), so this cap is what bounds the
     * CPU-bound verifies: 5 per issued challenge, and challenges come from
     * the browser-direct, per-network-limited /auth/wallet-nonce.
     */
    public const WALLET_LOGIN_CHALLENGE_MAX_FAILURES = 5;

    /**
     * Window for those per-challenge counts. A challenge lives 300 s; with a
     * 3600 s window at most 300/3600 of a count can fade while it is live
     * (5 × 1/12 ≈ 0.42 of an attempt, never a whole one) — the
     * TWO_FA_ATTEMPT_WINDOW reasoning.
     */
    public const WALLET_LOGIN_CHALLENGE_WINDOW = 3600;

    /**
     * Throttle a sign-in attempt per IDENTITY plus a route-wide ceiling, both
     * with EXPLICIT bucket keys (Throttle otherwise keys an anonymous caller
     * by action + client IP — the shared-BFF-IP problem this replaces).
     *
     * $identity is hashed, so the bucket key never carries the raw wallet
     * address or provider id. Returns false (→ 429) when either bucket is
     * exhausted.
     */
    public static function allowIdentityAttempt(
        string $action,
        string $identity,
        int $perIdentity,
        int $global,
        bool $countDenied = true
    ): bool {
        if (!\BCC\Core\Security\Throttle::allow($action . '_global', $global, 60, $action . '_global', $countDenied)) {
            // The route-wide ceiling tripping means EVERY identity is now
            // refused — a flood, or the ceiling set too low for real traffic.
            // Count it so it is visible, never silent.
            if (class_exists(\BCC\Core\Observability\DegradationMetrics::class)) {
                \BCC\Core\Observability\DegradationMetrics::record('auth_throttle', $action . '_ceiling');
            }
            return false;
        }
        if (\BCC\Core\Security\Throttle::allow($action, $perIdentity, 60, self::identityBucketKey($action, $identity), $countDenied)) {
            return true;
        }
        if (!$countDenied) {
            // F-290: a refused call gives back the ceiling slot it charged.
            self::releaseThrottle($action . '_global', 60, $action . '_global');
        }
        return false;
    }

    /**
     * Give back both slots allowIdentityAttempt() charged — for an attempt
     * that turned out not to be the identity's (wallet-login: a signature
     * that verified against none of the address's challenges).
     */
    public static function releaseIdentityAttempt(string $action, string $identity): void
    {
        self::releaseThrottle($action, 60, self::identityBucketKey($action, $identity));
        self::releaseThrottle($action . '_global', 60, $action . '_global');
    }

    /** $identity is hashed, so the bucket key never carries the raw address or provider id. */
    private static function identityBucketKey(string $action, string $identity): string
    {
        return $action . ':' . substr(hash('sha256', $identity), 0, 32);
    }
    /** Anon-IP-keyed (per-minute) throttle for /auth/oauth-complete. */
    public const OAUTH_COMPLETE_RATE_LIMIT = 5;
    /** OAuth provider-token transient TTL: 15 minutes. */
    public const OAUTH_PROVIDER_TOKEN_TTL = 900;
    /** User meta key prefix for stored OAuth provider IDs, e.g. _bcc_oauth_google. */
    public const META_OAUTH_PREFIX = '_bcc_oauth_';

    /**
     * User meta key for email-verification state.
     *   '0' = pending verification (set at email-signup).
     *   '1' = verified (set by /auth/verify-email or at wallet-signup).
     *   ''  = not present (legacy user, grandfathered through login gate).
     */
    public const META_EMAIL_VERIFIED = '_bcc_email_verified';

    /**
     * User meta key: '1' while a SIGN-UP is still waiting for its email code, so
     * the code that finishes it sends the welcome mail, once. Written with the
     * sign-up's '0' (markSignupAwaitingEmail); removed when the welcome goes, when
     * a password reset confirms the address, and when the address changes outside
     * BCC. A legacy account, an email change or a second confirmation never has it.
     *
     * ⚠ Write it only while an account is being CREATED: the clean-up of
     * unfinished sign-ups deletes accounts by it (isAbandonedEmailSignup()
     * in PasswordAuthController).
     */
    public const META_WELCOME_DUE = '_bcc_welcome_due';

    /**
     * H1: user meta holding the generation of the user's emailed
     * verification links (see storeVerifyToken). Absent = 0. Bumped by
     * revokeEmailVerification(), by finalizeVerification() so that the
     * other links still out stop working once the address is proven, and by
     * every credential rotation: a completed password reset, the signed-in
     * password change, "sign out everywhere" and a password set by staff
     * (see voidVerifyLinks(), voidEmailProofs() and
     * voidEmailProofsAfterRotation()).
     */
    public const META_VERIFY_LINK_GEN = 'bcc_verify_link_gen';

    /**
     * Per-ACCOUNT limit (per 60 s) on cheap self-scoped writes — profile, prefs,
     * privacy, onboarding, mark-read, highlights, primary hall… (F-134). One
     * shared 'me_write' bucket; generous, because mark-read and celebrations
     * fire from ordinary UI use.
     */
    public const ME_WRITE_RATE_LIMIT = 120;

    /** Per-ACCOUNT handle changes per HOUR (F-134), on top of ME_WRITE_RATE_LIMIT. */
    public const HANDLE_CHANGE_RATE_LIMIT = 10;

    /** OTP transient TTL: 15 minutes. */
    public const OTP_TTL = 900;

    /**
     * Wrong email-verification codes allowed per (user, current code) before
     * that code is burned (F-48). A correct code signs the caller in, so the
     * per-IP VERIFY_EMAIL_RATE_LIMIT alone did not bound an attacker who
     * spreads guesses across addresses. Mirrors TWO_FA_MAX_FAILURES (F-124).
     */
    public const VERIFY_EMAIL_MAX_FAILURES = 5;
    /** Verify-token transient TTL: 24 hours. */
    public const TOKEN_TTL = 86400;

    /** Minimum password length at signup. WP itself accepts shorter, we don't. */
    public const SIGNUP_MIN_PASSWORD_LENGTH = 8;

    /**
     * A typed password as WordPress stores it. wp_hash_password() leaves out
     * the spaces at both ends, wp_check_password() doesn't: so every length
     * is counted, and every password compared, without them.
     */
    public static function typedPassword(mixed $typed): string
    {
        return is_string($typed) ? trim($typed) : '';
    }

    /**
     * JWT lifetime — 7 days for V1.
     *
     * Trade-off (locked 2026-04): a longer-lived token means we can ship
     * V1 without a refresh-token flow. The cost is a wider blast radius
     * if a token is exfiltrated (no proactive expiry → sole revocation
     * path is a `wp_salt('auth')` rotation, which invalidates every
     * outstanding token at once).
     *
     * Tightening to 3600 = 1 hour requires:
     *   - a refresh endpoint (POST /auth/refresh)
     *   - frontend silent-refresh handling in NextAuth
     *   - a rotating-refresh-token store (httpOnly cookie or DB row)
     *
     * Doing that is a one-constant flip in JwtToken::TTL_SECONDS plus a
     * refresh route — but until those land, 7 days is the right
     * ergonomic choice for V1. Single source of truth lives in
     * JwtToken; we expose it here for response payloads.
     */
    public const JWT_TTL_SECONDS = JwtToken::TTL_SECONDS;

    /**
     * Structure A: whether the frontend shows its "Admin" avatar group.
     * Every response that carries `suspended` carries this too (the sign-in
     * responses, /auth/refresh and /auth/session).
     *
     * It is exactly the admin routes' check (BearerAuth::requireAdmin(), the
     * `manage_options` capability), applied to the user the response is
     * about, through BearerAuth::userIsAdmin(), so the two cannot drift.
     *
     * ⛔ DISPLAY ONLY (security's condition on `in_good_standing`, applied
     * here too). It hides or shows a menu group and nothing else; it must
     * NEVER become an input to a server-side decision, not a trusted token
     * claim and not a gate. The admin routes enforce on every request.
     *
     * A failed capability lookup is false (the group stays hidden) and never
     * fails the auth response it decorates, as resolveInGoodStanding()'s
     * lookup does not.
     */
    public static function resolveCanModerate(int $userId): bool
    {
        try {
            return \BCC\Trust\Core\Support\BearerAuth::userIsAdmin($userId);
        } catch (\Throwable $e) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                // The class and code, never the message (AuthLogPrivacyTest).
                Logger::warning('[bcc-trust] admin capability lookup failed; the admin group is reported hidden', [
                    'user_id'   => $userId,
                    'exception' => get_class($e),
                    'code'      => $e->getCode(),
                ]);
            }

            return false;
        }
    }

    /**
     * F-305 (user decision 2026-11-12): a suspended member may SIGN IN,
     * read-only, and must be told why they cannot post, comment or vote.
     * Every sign-in response, /auth/refresh and /auth/session carry this
     * flag; the frontend shows the notice from it.
     *
     * Admin bypass OFF, as at the write gates: the flag matches what the
     * member will actually be refused. UNKNOWN (null, the state could not
     * be read) is false: this is display, a DB blip must not show a
     * suspension notice, and every write gate re-checks on its own.
     */
    public static function resolveSuspended(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        return \BCC\Core\Permissions\Permissions::suspensionState($userId, false) === true;
    }

    /**
     * Resolve the in_good_standing boolean for the auth response. Reads
     * the user's reputation tier (single repo call) and routes through
     * the canonical UserViewService::isInGoodStanding tier-mapping so
     * the source of truth stays in one place.
     *
     * Wrapped to fail-open: any error returns true (the more permissive
     * default). The auth response should never block on a downstream
     * tier-lookup failure — worst-case the chrome stamp shows on a user
     * who's technically not in good standing, which is recoverable on
     * next login.
     *
     * ⛔ DISPLAY ONLY (F-469, security's condition). The frontend uses this
     * field for the footer stamp and nothing else. It must NEVER become an
     * input to a server-side decision: not a trusted token claim, not a
     * gate, not a filter. Anything that decides by standing reads
     * ReputationRepository::getTierOrUnknown() and refuses on unknown.
     */
    public static function resolveInGoodStanding(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            $tier = Plugin::instance()->reputationRepository()->getTier($userId);
            return UserViewService::isInGoodStanding($tier);
        } catch (\Throwable $e) {
            Logger::warning('[AuthEndpoint] in_good_standing lookup failed; fail-open', [
                'user_id'   => $userId,
                'exception' => get_class($e),
                'code'      => $e->getCode(),
            ]);
            return true;
        }
    }

    /**
     * True when a WP_Error from wp_insert_user reflects a MySQL
     * duplicate-key error — the actual atomic serializer firing for a
     * race-winner / race-loser pair on the user_login UNIQUE constraint.
     *
     * wp_insert_user wraps the $wpdb->insert failure as
     * WP_Error('db_insert_error') with the MySQL error string in the
     * data slot. Detection is by substring on a stable MySQL phrase.
     */
    public static function isDuplicateKeyError(\WP_Error $error): bool
    {
        if ($error->get_error_code() !== 'db_insert_error') {
            return false;
        }
        $data = $error->get_error_data();
        if (!is_string($data)) {
            return false;
        }
        return str_contains($data, 'Duplicate entry');
    }

    /**
     * Shared finalization path for both OTP and token verification.
     *
     * Sets _bcc_email_verified = '1', cleans up any remaining OTP
     * transient, sets the WP session cookie, and mints a JWT. The
     * response shape matches /auth/login so the frontend can treat
     * both identically.
     */
    public static function finalizeVerification(int $userId): WP_REST_Response
    {
        $user = get_userdata($userId);
        if (!($user instanceof \WP_User)) {
            return ApiResponse::error('bcc_internal_error', 'User not found.', 500);
        }

        // Only the code that finishes a SIGN-UP gets the welcome mail. A member
        // confirming an older address (no marker), after an address change, or a
        // second time never does. The key is CLAIMED before anything is sent: the
        // delete answers true only to the request whose delete removed the row, so
        // two codes finishing at once cannot both send it.
        $dueByKeys  = (string) get_user_meta($userId, self::META_WELCOME_DUE, true) === '1'
            && (string) get_user_meta($userId, self::META_EMAIL_VERIFIED, true) === '0';
        $claimed    = delete_user_meta($userId, self::META_WELCOME_DUE);
        $welcomeDue = $dueByKeys && $claimed;

        update_user_meta($userId, self::META_EMAIL_VERIFIED, '1');

        // The address is proven: every other verify link still out for this
        // account stops working (each one records the generation it was
        // mailed under; see consumeVerifyToken). A resend mails a fresh one.
        self::voidVerifyLinks($userId);

        // Clean up the OTP transient regardless of which path was used.
        // Token-path verification bypasses consumeOtpForUser but the OTP
        // transient should not linger past a successful verification.
        delete_transient('bcc_otp_' . (string) $userId);

        $handle = (string) get_user_meta($userId, HandleService::META_HANDLE, true);
        if ($handle === '') {
            return ApiResponse::error(
                'bcc_invalid_state',
                'Account is missing a handle.',
                409
            );
        }

        // No WordPress auth cookie: BCC sessions are bearer tokens only
        // (see SessionController::logoutEverywhere).
        wp_set_current_user($userId);

        // Email ownership just changed hands from "unproven" to "proven".
        // Revoke every Bearer token minted before this point: if someone
        // else created the account with this address (the pre-hijack case),
        // their sessions must not survive the inbox owner's verification.
        // Every account reaching here had a TYPED address (password, X,
        // wallet, or a legacy account via resend) — provider-verified
        // signups never do — so this runs on every verification.
        // Revoke FIRST, then mint: the token below carries the bumped
        // version and is the verifier's working session.
        JwtToken::revokeAllForUser($userId);
        $token = JwtToken::encodeNewSession($userId, $handle);

        Logger::audit('email_verified', [
            'user_id' => $userId,
            'via'     => 'rest',
        ]);

        do_action('bcc_email_verified', $userId);

        // Welcome email — best-effort, never throws. Sent once at the moment
        // the account transitions from pending → active. FrontendRedirect
        // resolves the floor URL from the same env var used everywhere else.
        if ($welcomeDue) {
            AuthMailer::sendWelcomeEmail(
                $user->user_email,
                $handle,
                FrontendRedirect::defaultReturn('/')
            );
        }

        $response = ApiResponse::ok([
            'user_id'          => $userId,
            'handle'           => $handle,
            'token'            => $token,
            'expires_in'       => self::JWT_TTL_SECONDS,
            'token_type'       => 'Bearer',
            'in_good_standing' => self::resolveInGoodStanding($userId),
            // F-305: a suspended member signs in READ-ONLY; the client shows
            // the suspension notice from this flag. Every write gate refuses.
            'suspended'        => self::resolveSuspended($userId),
            'can_moderate'     => self::resolveCanModerate($userId),
            // How many wallets are linked to the account the caller just
            // proved the email of. > 0 tells the frontend to show "this
            // account has a wallet linked — is it yours?" (it lists them via
            // the owner-only GET /wallets with the fresh token above, and
            // removes one via DELETE /wallets/{id}). A count only — no wallet
            // detail rides an auth response (wallet-privacy policy).
            'linked_wallet_count' => self::linkedWalletCount($userId),
        ]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Number of wallet links on the account, for the post-verification
     * "is this wallet yours?" prompt. Reads through the fail-CLOSED
     * repository path; if the read does not run, logs and returns 0 so the
     * verification itself still completes (the prompt is advisory — the
     * owner can always review wallets in Settings).
     */
    private static function linkedWalletCount(int $userId): int
    {
        try {
            return count(WalletRepository::getForUserOrThrow($userId));
        } catch (\Throwable $e) {
            Logger::warning('[bcc-trust] verify-email: linked wallet count unavailable', [
                'user_id'   => $userId,
                'exception' => get_class($e),
                'code'      => $e->getCode(),
            ]);
            return 0;
        }
    }

    /**
     * Generate a 6-digit OTP string, zero-padded.
     * Uses random_int() (CSPRNG). The string is returned in plain text
     * so it can be shown to the user and emailed; storage is via
     * storeOtpForUser() which HMAC-hashes it before writing.
     */
    public static function generateOtp(): string
    {
        return sprintf('%06d', random_int(0, 999999));
    }

    /**
     * Generate a single-use verify token (64 hex chars = 256 bits).
     * Stored in a transient keyed by a hash of the token (twoFaChallengeKey),
     * never the token itself; the value is the userId with its link
     * generation and address (storeVerifyToken).
     * Consuming deletes the transient (single-use).
     */
    public static function generateVerifyToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Store an HMAC-SHA256 hash of the OTP for $userId, bound to $email,
     * the address the code is mailed to.
     *
     * Keyed by `bcc_otp_{userId}` so any concurrent call (e.g. from
     * resendVerification) overwrites the previous OTP atomically.
     * Value: `{code hmac}:{address mac}` (see addressMac). TTL: OTP_TTL
     * seconds (15 minutes).
     */
    public static function storeOtpForUser(int $userId, string $otpCode, string $email): void
    {
        $key  = 'bcc_otp_' . (string) $userId;
        $hash = hash_hmac('sha256', $otpCode, (string) wp_salt('auth'));
        set_transient($key, $hash . ':' . self::addressMac($email), self::OTP_TTL);
    }

    /**
     * Store a verify token mapped to $userId, bound to $email, the address
     * the link is mailed to.
     *
     * Key: `bcc_vt_{hash of token}`, value: `{userId}:{gen}:{address mac}`,
     * TTL: TOKEN_TTL (24 h). Multiple tokens can be live at once (one per
     * resend call). They are keyed by token, so they cannot be deleted by
     * user; instead each one records the user's link generation
     * (META_VERIFY_LINK_GEN), and voidVerifyLinks() bumps it to void them
     * all.
     */
    public static function storeVerifyToken(string $token, int $userId, string $email): void
    {
        set_transient(
            'bcc_vt_' . self::twoFaChallengeKey($token),
            $userId . ':' . self::verifyLinkGeneration($userId) . ':' . self::addressMac($email),
            self::TOKEN_TTL
        );
    }

    /**
     * The generation a link mailed NOW records. Left unguarded on purpose: a
     * failed read records 0, and a link that records a stale generation is
     * refused when it is used, so the failure is closed in effect.
     */
    private static function verifyLinkGeneration(int $userId): int
    {
        $gen = get_user_meta($userId, self::META_VERIFY_LINK_GEN, true);
        return is_numeric($gen) ? max(0, (int) $gen) : 0;
    }

    /**
     * The account's link generation from a guarded read (bcc-core
     * UserMetaRepository, never the meta cache), or null when it cannot be
     * read. Every row counts and the highest wins: update_metadata() falls
     * through to an INSERT when its own lookup fails, and a void only ever
     * raises the value.
     */
    private static function verifyLinkGenerationOrUnknown(int $userId): ?int
    {
        $values = UserMetaRepository::valuesOrUnknown([$userId], [self::META_VERIFY_LINK_GEN], true);
        if ($values === null) {
            return null;
        }
        $gen = 0;
        foreach ($values[$userId][self::META_VERIFY_LINK_GEN] ?? [] as $value) {
            if (is_numeric($value)) {
                $gen = max($gen, (int) $value);
            }
        }
        return $gen;
    }

    /**
     * Void every verify link mailed to $userId so far (see storeVerifyToken).
     *
     * Called when the address is proven (finalizeVerification), when it is
     * no longer proven (revokeEmailVerification), and through
     * voidEmailProofs() / voidEmailProofsAfterRotation() by every credential
     * rotation: a verify link signs its account in, so like the bearer
     * tokens it must not outlive one.
     *
     * The current generation comes from a guarded read. When it cannot be
     * read, the generation jumps to a value no link can have recorded (the
     * current time in milliseconds, as JwtToken::revokeAllForUser() does for
     * the token version): links record small counters, or an earlier value
     * of this, and are compared for equality.
     *
     * @return bool false when the write did not land: the links still work.
     */
    public static function voidVerifyLinks(int $userId): bool
    {
        $known = self::verifyLinkGenerationOrUnknown($userId);
        $next  = $known !== null ? $known + 1 : (int) floor(microtime(true) * 1000);
        if (update_user_meta($userId, self::META_VERIFY_LINK_GEN, (string) $next) !== false) {
            return true;
        }

        // update_user_meta() also answers false when the stored value already
        // equals $next: another void that ran at the same moment wrote it.
        // The links are void then too. Only a generation still below $next
        // (or one that cannot be read) means this write did not land.
        $after = self::verifyLinkGenerationOrUnknown($userId);
        return $after !== null && $after >= $next;
    }

    /**
     * A credential rotation ends every emailed sign-in proof of the account:
     * every verify link mailed so far is voided, and the pending email code
     * is burned. Each one completes a verification, which signs the account
     * in, so neither may outlive a rotation (the caller revokes the bearer
     * tokens). Two forms:
     *
     *   - this one, for a rotation that can still be REFUSED (the signed-in
     *     password change, and the app's reset route, before their password
     *     writes): the code is burned only once the links are void, so a
     *     void that did not land changes nothing and the caller answers "try
     *     again". A refused request rotates nothing, so the code has nothing
     *     to outlive; the retry burns it.
     *   - voidEmailProofsAfterRotation(), for a rotation that already
     *     happened.
     *
     * An account still waiting on its email confirmation loses its pending
     * link and code WITHOUT being confirmed; the member asks for a new one,
     * which goes to the same inbox.
     *
     * @return bool false when the link void did not land: the links and the
     *              code still work. A code that could not be burned after
     *              the links were voided is logged (burnEmailOtp()) and does
     *              not make this false: the links are void, so the caller
     *              goes on.
     */
    public static function voidEmailProofs(int $userId): bool
    {
        if (!self::voidVerifyLinks($userId)) {
            return false;
        }
        self::burnEmailOtp($userId);
        return true;
    }

    /**
     * voidEmailProofs() for a rotation that already happened and can no
     * longer be refused: every completed password reset
     * (UserLifecycleService::onPasswordReset: core's reset form, PeepSo's
     * reset page, and the app's route, whose reset_password() call reaches
     * it), a password set by staff (UserLifecycleService::onProfileUpdate),
     * and "sign out everywhere". The link void and the code burn are each
     * attempted whatever the other's result: neither may outlive the
     * rotation, so a failed void still burns the code.
     *
     * @return bool false when the link void did not land: the links still
     *              work (the caller logs it). A code that could not be
     *              burned is logged by burnEmailOtp().
     */
    public static function voidEmailProofsAfterRotation(int $userId): bool
    {
        $voided = self::voidVerifyLinks($userId);
        self::burnEmailOtp($userId);
        return $voided;
    }

    /**
     * H1: a keyed hash of an address, case- and space-insensitive, so a
     * verification code or link can record which address it was mailed to
     * without storing the address. Keyed by the auth salt, so the stored
     * value cannot be matched against a list of guessed addresses.
     */
    private static function addressMac(string $email): string
    {
        return hash_hmac('sha256', 'bcc-verify-address|' . strtolower(trim($email)), (string) wp_salt('auth'));
    }

    /**
     * H1: the address a verification of $userId would prove NOW: the
     * sign-up's pending address while user_email is still the stand-in one
     * (applyPendingSignupEmail then moves it into user_email),
     * and user_email in every other case, including a pending address left
     * behind after user_email changed. '' when there is no such user.
     *
     * The ONE rule for which address a verification is about. Verify binds
     * to it (isBoundToVerificationTarget) and resend mails only it
     * (EmailVerificationController::resendVerification), so a resend never
     * mails an address whose code verify would refuse.
     */
    public static function verificationAddress(int $userId): string
    {
        $user = get_userdata($userId);
        if (!$user instanceof \WP_User) {
            return '';
        }
        $address = (string) $user->user_email;
        $pending = PendingEmailService::pendingSignupEmail($userId);
        if ($pending !== '' && AccountRecoveryService::isPlaceholderEmail($address)) {
            $address = $pending;
        }
        return $address;
    }

    /**
     * H1: is $email, case- and space-insensitively, the address a
     * verification of $userId would prove now (verificationAddress)?
     */
    public static function isVerificationAddress(int $userId, string $email): bool
    {
        $target = self::verificationAddress($userId);
        return $target !== '' && hash_equals(self::addressMac($target), self::addressMac($email));
    }

    /**
     * H1: was $addressMac (stored with a code or link) the address a
     * verification of $userId would prove now (verificationAddress)?
     *
     * A code or link proves only the inbox it was mailed to. Without this a
     * code or link mailed to one address could mark another verified once
     * user_email changed, by any route, a direct database write included.
     * An unbound value (mailed before this check existed, so with no address
     * mac) never matches: fail closed, and the member asks for a new email.
     */
    private static function isBoundToVerificationTarget(int $userId, string $addressMac): bool
    {
        if ($addressMac === '') {
            return false;
        }
        $target = self::verificationAddress($userId);
        return $target !== '' && hash_equals(self::addressMac($target), $addressMac);
    }

    /**
     * H1: the account's email is no longer a proven address. Called when
     * user_email changes OUTSIDE PendingEmailService (core REST, wp-admin,
     * any plugin calling wp_update_user): nobody proved the new address.
     *
     *   - META_EMAIL_VERIFIED = '0', so OAuth stops linking by that email
     *     (mayLinkOauthByEmail) and password sign-in asks for verification;
     *   - the pending email-verification code is burned, and every emailed
     *     verification link is voided (the link generation is bumped);
     *   - a wallet sign-up's pending address is dropped. Otherwise a resend
     *     would still mail a fresh code and link to it (the typed address,
     *     perhaps the attacker's), and verifying them would finalise the
     *     NEW user_email.
     *
     * Each code and link is also bound to the address it was mailed to
     * (isBoundToVerificationTarget), so this is the first of two locks: a
     * code or link for the old address no longer matches the new one either.
     */
    public static function revokeEmailVerification(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        update_user_meta($userId, self::META_EMAIL_VERIFIED, '0');
        delete_user_meta($userId, self::META_WELCOME_DUE); // an address change is not a sign-up
        self::burnEmailOtp($userId);
        self::voidVerifyLinks($userId);
        delete_user_meta($userId, PendingEmailService::META_PENDING_SIGNUP_EMAIL);
    }

    /**
     * Start (or restart) email verification for $userId at $email.
     *
     * Generates a fresh OTP (overwriting any previous one, so only the newest
     * mail's code works) and a single-use verify token, stores both, and
     * mails the standard verification email with a one-shot link to
     * /verify-email. The user completes it via POST /auth/verify-email
     * (EmailVerificationController), whose finalizeVerification() is the
     * ONLY place that sets META_EMAIL_VERIFIED = '1' for user_email.
     *
     * Does NOT touch META_EMAIL_VERIFIED — callers set '0' themselves where
     * the account is pending. Best-effort: AuthMailer never throws, and a
     * mail failure records a DegradationMetric without rolling anything back
     * (the user can resend via /auth/resend-verification).
     *
     * Shared by password signup, X signup (oauth-complete), wallet signup and
     * resendVerification — one sequence, so the paths cannot drift.
     *
     * H1: the code and the link are bound to $email, and verify only while
     * $email is the address a verification would prove (the pending sign-up
     * address, else user_email; see isBoundToVerificationTarget).
     */
    public static function beginEmailVerification(int $userId, string $email): void
    {
        $otpCode     = self::generateOtp();
        $verifyToken = self::generateVerifyToken();
        self::storeOtpForUser($userId, $otpCode, $email);
        self::storeVerifyToken($verifyToken, $userId, $email);

        // F-410: the link carries the TOKEN ONLY — never the address.
        //
        // The token is self-identifying (it encodes the user id), and
        // EmailVerificationController::verifyEmail() takes the token path
        // BEFORE it reads `email`, so nothing server-side needed the
        // address here; it was there to pre-fill the OTP form.
        //
        // ⚠ A verification link leaks further than the inbox it was sent
        // to: it is forwarded, pasted into support chats, and lands in
        // proxy and referrer logs. Carrying the address made every one of
        // those a disclosure of who the account belongs to, on top of the
        // token. Dropping it costs only the pre-fill, which the frontend
        // handles by asking.
        $verifyPath = '/verify-email?token=' . rawurlencode($verifyToken);
        AuthMailer::sendVerificationEmail(
            $userId,
            $email,
            $otpCode,
            FrontendRedirect::defaultReturn($verifyPath)
        );
    }

    /**
     * A new account whose email is not proven yet: '0' (the sign-in and link-by-email
     * gates) and the welcome mail owed to the code that finishes this sign-up.
     */
    public static function markSignupAwaitingEmail(int $userId): void
    {
        update_user_meta($userId, self::META_EMAIL_VERIFIED, '0');
        update_user_meta($userId, self::META_WELCOME_DUE, '1');
    }

    /**
     * Did this account never finish signing up? It still carries the sign-up
     * marker (META_WELCOME_DUE: only the creation of an account writes it,
     * and it goes for good when the address is confirmed or changed), its
     * address was never confirmed, and it has no other way in.
     *
     * An account created with a wallet finished its sign-up when that wallet
     * was linked (META_SIGNUP_WALLET_LINK), whatever became of the wallet.
     */
    public static function isUnfinishedSignup(int $userId): bool
    {
        return $userId > 0
            && (string) get_user_meta($userId, self::META_WELCOME_DUE, true) === '1'
            && (string) get_user_meta($userId, self::META_EMAIL_VERIFIED, true) === '0'
            && (string) get_user_meta($userId, AccountRecoveryService::META_SIGNUP_WALLET_LINK, true) === ''
            && self::hasNoOtherWayIn($userId);
    }

    /**
     * No sign-in link, no connection bound as a way to sign in, and no linked
     * wallet: nothing but a password, if that.
     *
     * Fails closed: an unreadable wallet list counts as "has a wallet".
     */
    public static function hasNoOtherWayIn(int $userId): bool
    {
        foreach (array_keys((array) get_user_meta($userId)) as $metaKey) {
            // A sign-in link, or a connection bound as a way to sign in
            // (its marker is outside the sign-in link prefix on purpose).
            if (str_starts_with((string) $metaKey, self::META_OAUTH_PREFIX)
                || str_starts_with((string) $metaKey, OAuthIdentityRepository::BOUND_PREFIX)
            ) {
                return false;
            }
        }
        try {
            return WalletRepository::getForUserOrThrow($userId) === [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Email state for a freshly created wallet-signup account.
     *
     * Sets META_EMAIL_VERIFIED = '0' — a wallet signature proves control of
     * the wallet, not of the inbox. A caller-supplied (real) address gets the
     * standard verification email, so its owner can prove it; a wallet
     * placeholder (`wallet-…@noreply.bcc.local`, no inbox) gets no mail and
     * stays '0'. Wallet users sign in with their wallet, so '0' gates nothing
     * for them except OAuth link-by-email (mayLinkOauthByEmail).
     */
    public static function startWalletSignupEmailVerification(int $userId, string $email): void
    {
        self::markSignupAwaitingEmail($userId);

        if ($email === '' || AccountRecoveryService::isPlaceholderEmail($email)) {
            return;
        }

        self::beginEmailVerification($userId, $email);
    }

    /**
     * Whether an OAuth sign-in may be linked into an existing account by
     * EMAIL match (oauthLogin's fallback after the provider-id lookup).
     *
     * Only an account whose user_email ownership was proven — exactly '1',
     * set by finalizeVerification() after an OTP/link verify, or by a
     * provider-verified signup — may be linked. Fail closed on '0'
     * (pending), '' (legacy, never verified) and anything else: an email
     * match against an unproven address proves nothing about identity, and
     * linking would let whoever typed a victim's address first receive the
     * victim's later sign-in (pre-account-takeover).
     */
    public static function mayLinkOauthByEmail(string $emailVerifiedFlag): bool
    {
        return $emailVerifiedFlag === '1';
    }

    /**
     * Whether an email forwarded by the OAuth bridge counts as verified BY
     * THE PROVIDER — the only case in which it may (a) be email-matched to an
     * existing account and (b) start a new account at '1'.
     *
     * Requires the signed bridge payload to say so explicitly
     * (`email_verified` is the JSON boolean `true` — not "1", not 1, not
     * "true") for a provider whose verification we trust (Google, GitHub), and a
     * well-formed address. Everything else fails closed: an email's mere
     * presence proves nothing, since a provider can return an unverified one.
     *
     * @param mixed $emailVerifiedClaim the bridge's `email_verified` value
     */
    public static function isProviderVerifiedEmail(string $provider, string $email, $emailVerifiedClaim): bool
    {
        return in_array($provider, ['google', 'github'], true)
            && $emailVerifiedClaim === true
            && $email !== ''
            && is_email($email) !== false;
    }

    /**
     * Opaque identity of the user's CURRENT email-verification code, or null
     * when none is pending. A hash of the stored HMAC — never the code — so a
     * per-code counter keyed on it starts fresh whenever a new code is sent.
     */
    public static function emailOtpIdentity(int $userId): ?string
    {
        $stored = get_transient('bcc_otp_' . (string) $userId);
        if ($stored === false || !is_string($stored) || $stored === '') {
            return null;
        }
        return substr(hash('sha256', $stored), 0, 32);
    }

    /**
     * Burn the user's pending email-verification code (the emailed link stays
     * valid).
     *
     * delete_transient() also answers false when there was nothing to delete,
     * so a false answer is checked by reading the code back: only a code
     * still there is a failed burn. That is logged with the user id only.
     *
     * @return bool false when the code is still there after the delete.
     */
    public static function burnEmailOtp(int $userId): bool
    {
        $key = 'bcc_otp_' . (string) $userId;
        if (delete_transient($key) || get_transient($key) === false) {
            return true;
        }
        Logger::warning('[bcc-trust] pending email code not burned; it still works until it expires', [
            'user_id' => $userId,
        ]);
        return false;
    }

    /**
     * Verify the submitted OTP code against the stored HMAC hash and,
     * on match, delete the transient (single-use). Returns true on match,
     * false on mismatch or expired/missing transient.
     *
     * Uses hash_equals() for timing-safe comparison — the HMAC prevents
     * length-extension attacks; hash_equals() prevents timing oracles.
     *
     * H1: a RIGHT code mailed to an address other than the one this
     * verification would prove (isBoundToVerificationTarget), or with no
     * recorded address, is consumed and refused. A wrong code is left in
     * place for a retry, as before.
     */
    public static function consumeOtpForUser(int $userId, string $otpCode): bool
    {
        $key    = 'bcc_otp_' . (string) $userId;
        $stored = get_transient($key);
        if ($stored === false || !is_string($stored) || $stored === '') {
            return false;
        }

        [$storedHash, $addressMac] = array_pad(explode(':', $stored, 2), 2, '');
        $expected = hash_hmac('sha256', $otpCode, (string) wp_salt('auth'));
        if (!hash_equals($expected, $storedHash)) {
            return false;
        }

        delete_transient($key);
        return self::isBoundToVerificationTarget($userId, $addressMac);
    }

    /**
     * Consume a verify token and return the associated userId, or null
     * when the token is missing, malformed, or already used. Consuming
     * deletes the transient immediately so the link is single-use.
     *
     * H1: these are consumed and refused:
     *   - a token from an older link generation (the account's email
     *     verification was revoked after it was mailed);
     *   - a token mailed to an address other than the one this verification
     *     would prove (isBoundToVerificationTarget), or with no recorded
     *     address.
     */
    public static function consumeVerifyToken(string $token): ?int
    {
        if ($token === '') {
            return null;
        }

        $key    = 'bcc_vt_' . self::twoFaChallengeKey($token);
        $stored = get_transient($key);
        if ($stored === false || !is_string($stored) || $stored === '') {
            return null;
        }

        [$idPart, $genPart, $addressMac] = array_pad(explode(':', $stored, 3), 3, '');
        $userId = (int) $idPart;
        if ($userId <= 0) {
            return null;
        }

        delete_transient($key);
        // A guarded read: a generation that cannot be read refuses the link
        // (it is already spent; the member asks for a new one). An unguarded
        // read answers 0 on a failure, which a link mailed before any void
        // records, so a voided link would pass.
        $current = self::verifyLinkGenerationOrUnknown($userId);
        if ($current === null || (int) $genPart !== $current) {
            return null;
        }
        if (!self::isBoundToVerificationTarget($userId, $addressMac)) {
            return null;
        }
        return $userId;
    }

    public static function toIso8601(int $epochSeconds): string
    {
        if ($epochSeconds <= 0) {
            return '';
        }
        return gmdate('Y-m-d\TH:i:s\Z', $epochSeconds);
    }

    /**
     * Map a HandleService::ERR_* code to a user-facing message. Kept
     * inline here (not in HandleService) so the service stays free of
     * presentation concerns — error codes are the contract, messages
     * are the caller's responsibility.
     */
    public static function handleErrorMessage(string $code): string
    {
        return match ($code) {
            HandleService::ERR_RESERVED => 'That handle is reserved.',
            default                     => 'Handle must be 3–20 chars, lowercase letters, digits, or hyphens, '
                                            . 'with no leading, trailing, or consecutive hyphens.',
        };
    }

    /**
     * Derive an internal wp_user_login from the BCC handle. The 'u_'
     * prefix keeps logins disjoint from handles so a future admin
     * looking up wp_users by login sees the BCC identity at a glance,
     * and avoids a collision class where someone signs up before BCC
     * existed and reserved a username we'd otherwise want to assign.
     */
    public static function deriveLogin(string $handle): string
    {
        return 'u_' . $handle;
    }

    /**
     * Deterministic placeholder email for a wallet-signup with no
     * caller-supplied email. WP requires a unique user_email; the token
     * keeps the address stable per wallet so a retry of the same wallet
     * collides with its own orphaned row rather than sprinkling unique
     * placeholders across wp_users.
     *
     * PRIVACY — the token is an HMAC keyed on `wp_salt('auth')`, NOT a
     * bare hash of the address. The previous form was
     * `substr(md5(strtolower($address)), 0, 16)`, which is a *guessable*
     * function of the wallet: Gravatar publishes `md5(user_email)` on
     * every avatar URL, so an attacker with a candidate address could
     * recompute the placeholder, hash it, and confirm which member owns
     * that wallet — a member↔wallet oracle. Keying on the site salt
     * (which the attacker does not know) closes that oracle while
     * preserving determinism-per-wallet. Existing pre-fix accounts are
     * repaired by includes/database/backfill-wallet-placeholder-emails.php.
     * See docs/wallet-privacy-policy.md.
     *
     * Determinism now depends on salt stability. If the site salt is
     * rotated between a partial-failure signup and its retry, the retry
     * produces a different placeholder and won't collide with the
     * orphaned row — the only cost is a stray subscriber with no wallet
     * link (no security impact; the wallet itself is still single-linked
     * by the wallet_links UNIQUE, and the primary orphan guard is the
     * wp_delete_user rollback in the signup handler, not this email).
     * Salt rotation is rare and manual; the trade against closing the
     * oracle is overwhelmingly worth it.
     *
     * FAILS CLOSED on an empty salt by THROWING — the caller converts it
     * to an internal error before any user row or nonce is consumed.
     * Emitting a random token instead would give the account a
     * nondeterministic identity (breaking retry idempotency) and mask a
     * real misconfiguration; a bare hash of the address would reopen the
     * oracle. Neither is acceptable, so we refuse. `wp_salt()`
     * auto-generates and persists salts, so an empty return is a genuine
     * "salts unreadable/undefined" signal, not a normal condition.
     *
     * Domain is AccountRecoveryService::PLACEHOLDER_EMAIL_DOMAIN
     * (`noreply.bcc.local`) — the single source of truth that
     * AccountRecoveryService::isPlaceholderEmail() reads back to tell a
     * real recovery email from a synthetic one. `noreply` makes the
     * no-mail intent explicit; `.local` keeps it firmly out of any
     * real-MX collision class.
     *
     * @throws \RuntimeException when wp_salt('auth') is empty.
     */
    public static function placeholderEmailForWallet(string $walletAddress): string
    {
        $salt = (string) wp_salt('auth');
        if ($salt === '') {
            throw new \RuntimeException(
                'wp_salt(auth) is empty; refusing to mint a wallet placeholder email.'
            );
        }

        return 'wallet-' . substr(hash_hmac('sha256', strtolower($walletAddress), $salt), 0, 16)
            . '@' . \BCC\Trust\Core\Services\AccountRecoveryService::PLACEHOLDER_EMAIL_DOMAIN;
    }

    /**
     * A stand-in address for an account whose typed address still waits for
     * its owner, and which has no wallet to derive one from (a sign-up with a
     * provider that confirmed no address). Random, so it says nothing about
     * the provider account. It needs no fixed value: a second sign-up with the
     * same provider account is refused by that account (OAuthIdentity), not by
     * the address.
     */
    public static function newPlaceholderEmail(): string
    {
        return 'signup-' . bin2hex(random_bytes(16))
            . '@' . AccountRecoveryService::PLACEHOLDER_EMAIL_DOMAIN;
    }

    // ── 2FA OTP / challenge-token helpers ─────────────────────────────

    /**
     * Transient-key fragment for a one-time token: a hash, so the raw token
     * (a bearer secret) never appears in an option or cache key name. Used
     * for the 2FA challenge, the email verify link, the OAuth hand-off and
     * the moderation undo token.
     *
     * A plain SHA-256 (truncated to 160 bits), not a keyed one: every token
     * hashed here is at least 128 random bits from random_bytes(), so the
     * name cannot be turned back into the token by guessing. A key would
     * add nothing, and a key rotation would void every live token.
     */
    public static function twoFaChallengeKey(string $challengeToken): string
    {
        return substr(hash('sha256', $challengeToken), 0, 40);
    }

    /**
     * Store the OTP for ONE challenge (F-124). Bound to the challenge, not
     * the user: a challenge can only ever guess — and burn — its own code.
     */
    public static function store2faOtp(string $challengeToken, string $otpCode): void
    {
        $hash = hash_hmac('sha256', $otpCode, (string) wp_salt('auth'));
        set_transient('bcc_2fa_otp_' . self::twoFaChallengeKey($challengeToken), $hash, self::TWO_FA_OTP_TTL);
    }

    public static function consume2faOtp(string $challengeToken, string $code): bool
    {
        $key    = 'bcc_2fa_otp_' . self::twoFaChallengeKey($challengeToken);
        $stored = get_transient($key);
        if ($stored === false || !is_string($stored) || $stored === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $code, (string) wp_salt('auth'));
        if (!hash_equals($expected, $stored)) {
            return false;
        }
        delete_transient($key);
        return true;
    }

    /**
     * Destroy a challenge's pending 2FA OTP (attempt cap reached — the code
     * can no longer be guessed; the user must sign in again for a new one).
     */
    public static function burn2faOtp(string $challengeToken): void
    {
        delete_transient('bcc_2fa_otp_' . self::twoFaChallengeKey($challengeToken));
    }

    /**
     * Register $token as the user's ONE live 2FA challenge (F-124).
     *
     * A per-user pointer names the current challenge; peek2faChallenge()
     * honours only that one, so a new login makes every earlier challenge
     * for the user unusable (for verify AND resend) and its OTP is deleted.
     * Without this, minting N challenges (each needs the password) would buy
     * N × TWO_FA_MAX_FAILURES guesses at a valid code. Consequence: a second
     * concurrent login (another device) cancels the first's pending 2FA.
     */
    public static function store2faChallenge(string $token, int $userId): void
    {
        $pointerKey = 'bcc_2fa_current_' . (string) $userId;
        $previous   = get_transient($pointerKey);
        if (is_string($previous) && $previous !== '') {
            delete_transient('bcc_2fa_otp_' . $previous);
        }
        $key = self::twoFaChallengeKey($token);
        set_transient('bcc_2fa_ct_' . $key, (string) $userId, self::TWO_FA_CHALLENGE_TTL);
        set_transient($pointerKey, $key, self::TWO_FA_CHALLENGE_TTL);
        // F-292: when this challenge was issued, for the absolute lifetime
        // a resend checks (rearm2faChallenge). Outlives any re-armed life.
        set_transient(
            'bcc_2fa_iat_' . $key,
            (string) time(),
            self::TWO_FA_CHALLENGE_MAX_AGE + self::TWO_FA_OTP_TTL
        );
    }

    /**
     * Validate a challenge token without consuming it. Returns userId, or null
     * when the token is unknown/expired OR has been superseded by a newer
     * login for the same user (only the current challenge is live).
     */
    public static function peek2faChallenge(string $token): ?int
    {
        if ($token === '') {
            return null;
        }
        $stored = get_transient('bcc_2fa_ct_' . self::twoFaChallengeKey($token));
        if ($stored === false || !is_string($stored) || $stored === '') {
            return null;
        }
        $id = (int) $stored;
        if ($id <= 0) {
            return null;
        }
        $current = get_transient('bcc_2fa_current_' . (string) $id);
        if (!is_string($current) || !hash_equals($current, self::twoFaChallengeKey($token))) {
            return null;
        }
        return $id;
    }

    /**
     * Keep a LIVE challenge alive for one more code lifetime, so a code
     * sent by a resend can actually be used (F-292). Before, a resend late
     * in the challenge's 10 minutes mailed a 5-minute code into a
     * challenge about to expire, and that code then failed with "session
     * expired".
     *
     * Re-arms the challenge AND the user's current-challenge pointer to
     * TWO_FA_OTP_TTL from now, so the code and its challenge end together.
     * Refuses (returns false) once the challenge is older than
     * TWO_FA_CHALLENGE_MAX_AGE, or when its issue time is unknown (a
     * challenge minted before this change): the caller then answers
     * "session expired", the same as for an ended challenge. The caller
     * must have checked peek2faChallenge() first.
     *
     * The wrong-code counters are NOT reset by this (they are keyed on the
     * challenge with a window far longer than its life — see
     * TWO_FA_ATTEMPT_WINDOW), so resends never buy extra guesses.
     */
    public static function rearm2faChallenge(string $token, int $userId): bool
    {
        if ($token === '' || $userId <= 0) {
            return false;
        }
        $key    = self::twoFaChallengeKey($token);
        $issued = get_transient('bcc_2fa_iat_' . $key);
        if (!is_string($issued) || $issued === '' || !ctype_digit($issued)) {
            return false;
        }
        if (time() - (int) $issued >= self::TWO_FA_CHALLENGE_MAX_AGE) {
            return false;
        }
        set_transient('bcc_2fa_ct_' . $key, (string) $userId, self::TWO_FA_OTP_TTL);
        set_transient('bcc_2fa_current_' . (string) $userId, $key, self::TWO_FA_OTP_TTL);
        return true;
    }

    /** Delete the challenge token transient (call after successful OTP verify). */
    public static function consume2faChallenge(string $token): void
    {
        if ($token !== '') {
            delete_transient('bcc_2fa_ct_' . self::twoFaChallengeKey($token));
        }
    }

    // ── OAuth provider-token helpers ──────────────────────────────────

    /**
     * @param array{provider: string, provider_id: string, email: string, email_verified: bool} $data
     */
    public static function storeOauthProviderToken(string $token, array $data): void
    {
        set_transient('bcc_oauth_pt_' . self::twoFaChallengeKey($token), wp_json_encode($data), self::OAUTH_PROVIDER_TOKEN_TTL);
    }

    /**
     * Read the provider token without deleting it (safe for validation passes).
     *
     * @return array<array-key, mixed>|null
     */
    public static function peekOauthProviderToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $raw = get_transient('bcc_oauth_pt_' . self::twoFaChallengeKey($token));
        if ($raw === false || !is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** Delete the provider token (call after successful user creation). */
    public static function consumeOauthProviderToken(string $token): void
    {
        if ($token !== '') {
            delete_transient('bcc_oauth_pt_' . self::twoFaChallengeKey($token));
        }
    }

    /**
     * Single-use nonce gate for the signed /auth/oauth bridge request.
     *
     * Returns true the FIRST time a given nonce is seen (and marks it seen
     * for $ttl seconds), false on reuse — so a captured, still-in-window
     * signed request cannot be replayed. The nonce is hashed into the
     * transient key to bound its length and keep arbitrary header bytes out
     * of the key name.
     *
     * Callers MUST verify the request signature BEFORE consuming a nonce, so
     * a flood of bad-signature requests can't churn the transient store.
     * The tiny get→set window is acceptable: within it the only replay is
     * the identical, already-authentic request racing itself, which is not
     * a meaningful attack, and the timestamp-skew check bounds the rest.
     */
    public static function consumeOauthBridgeNonce(string $nonce, int $ttl): bool
    {
        if ($nonce === '') {
            return false;
        }
        $key = 'bcc_oauth_nonce_' . hash('sha256', $nonce);
        if (get_transient($key) !== false) {
            return false;
        }
        set_transient($key, 1, $ttl);
        return true;
    }
}
