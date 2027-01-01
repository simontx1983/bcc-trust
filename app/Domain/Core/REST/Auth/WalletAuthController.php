<?php
/**
 * WalletAuthController — /auth wallet-signature routes.
 *
 * Routes:
 *   - GET  /auth/nonce         — authed wallet-signature challenge
 *   - POST /auth/wallet-link   — verify signature + link wallet to user
 *   - GET  /auth/wallet-nonce  — anonymous wallet-signature challenge
 *   - POST /auth/wallet-nonce  — the same, with a text of its own per request
 *   - POST /auth/wallet-login  — verify signature → resolve user → JWT
 *   - POST /auth/wallet-signup — verify signature → create user + link → JWT
 *
 * Split out of AuthEndpoint (Phase 11 architecture split #3 of 4). Route
 * blocks + handler bodies are VERBATIM; shared helpers + constants moved
 * to AuthSupport. No auth logic, signature-verification, or key string
 * changed.
 *
 * @package BCC\Trust\Core\REST\Auth
 * @since V1 (Phase 11 split — 2026-06)
 */

namespace BCC\Trust\Core\REST\Auth;

use BCC\Core\Crypto\WalletVerifier;
use BCC\Core\Log\Logger;
use BCC\Core\ServiceLocator;
use BCC\Core\Wallet\WalletIdentityService;
use BCC\Core\Wallet\WalletVerificationRequest;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Core\Support\WalletAddressValidator;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ChainRow from \BCC\Core\Contracts\ChainReadInterface
 */
final class WalletAuthController
{
    public static function register(): void
    {
        $instance = new self();

        // GET /auth/nonce — generate a wallet-signature challenge.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/nonce',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'nonce'],
                // Auth is checked inside the handler so unauthenticated
                // requests can return the canonical error envelope.
                'permission_callback' => '__return_true',
                'args' => [
                    'chain_slug' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'wallet_address' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    // F-253: what the signature will approve. Omitted =
                    // 'verify' (wallet linking, claims, recovery email).
                    'purpose' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );

        // POST /auth/wallet-link — verify signature + link wallet.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/wallet-link',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'walletLink'],
                'permission_callback' => '__return_true',
                'args' => [
                    'wallet_address' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'signature' => [
                        'required' => true,
                        'type'     => 'string',
                    ],
                    'wallet_type' => [
                        'required'          => false,
                        'type'              => 'string',
                        'default'           => 'user',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'label' => [
                        'required'          => false,
                        'type'              => 'string',
                        'default'           => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'extra' => [
                        'required' => false,
                        'type'     => 'object',
                        'default'  => [],
                    ],
                ],
            ]
        );

        // GET /auth/wallet-nonce — anonymous wallet-signature challenge.
        // Public sibling of /auth/nonce: same payload shape, but no
        // existing-user requirement. Drives both /auth/wallet-login and
        // /auth/wallet-signup. Stored in a separate transient keyspace
        // so an anon nonce can never be replayed against /auth/wallet-link
        // (the authed link path) or vice versa.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/wallet-nonce',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'walletNonce'],
                'permission_callback' => '__return_true',
                'args' => [
                    'chain_slug' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'wallet_address' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // POST /auth/wallet-nonce — a sign-in text of its own for this
        // request. Its `nonce` is the code that wallet-login and
        // wallet-signup take. The GET above stays for a website that doesn't
        // send the code yet. One limit for both.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/wallet-nonce',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'walletOwnNonce'],
                'permission_callback' => '__return_true',
                'args' => [
                    'chain_slug' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'wallet_address' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        // POST /auth/wallet-login — verify a signature, look up the user
        // the wallet is linked to, mint + return a JWT. The
        // wallet-as-credential equivalent of /auth/login.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/wallet-login',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'walletLogin'],
                'permission_callback' => '__return_true',
                'args' => [
                    'wallet_address' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'signature' => [
                        'required' => true,
                        'type'     => 'string',
                    ],
                    // The code of an own text (POST /auth/wallet-nonce). No
                    // type on purpose: see ownCode().
                    'nonce' => [
                        'required' => false,
                    ],
                    'extra' => [
                        'required' => false,
                        'type'     => 'object',
                        'default'  => [],
                    ],
                ],
            ]
        );

        // POST /auth/wallet-signup — verify a signature, create a new
        // user (with a placeholder email if none supplied), link the
        // wallet, mint + return a JWT. The wallet-as-credential
        // equivalent of /auth/signup.
        register_rest_route(
            AuthSupport::ROUTE_NAMESPACE,
            '/auth/wallet-signup',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'walletSignup'],
                'permission_callback' => '__return_true',
                'args' => [
                    'wallet_address' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'signature' => [
                        'required' => true,
                        'type'     => 'string',
                    ],
                    'nonce' => [
                        'required' => false, // as at wallet-login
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
                    'extra' => [
                        'required' => false,
                        'type'     => 'object',
                        'default'  => [],
                    ],
                ],
            ]
        );
    }

    public function nonce(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        if (!\BCC\Core\Security\Throttle::allow('wallet_challenge', AuthSupport::NONCE_RATE_LIMIT, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please wait.', 429);
        }

        $chainSlug     = (string) $request->get_param('chain_slug');
        $walletAddress = (string) $request->get_param('wallet_address');

        if ($chainSlug === '' || $walletAddress === '') {
            return ApiResponse::error('bcc_invalid_request', 'chain_slug and wallet_address are required.', 400);
        }

        $chainId = \BCC\Core\ServiceLocator::resolveChainRead()->resolveId($chainSlug);
        if ($chainId === null) {
            return ApiResponse::error('bcc_invalid_request', 'Unsupported chain.', 400);
        }

        $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getById($chainId);
        if ($chain === null) {
            return ApiResponse::error('bcc_invalid_request', 'Chain not found.', 400);
        }

        if (!WalletAddressValidator::validate($walletAddress, (string) $chain->chain_type)) {
            return ApiResponse::error('bcc_invalid_request', 'Invalid wallet address format.', 400);
        }

        // F-253: a challenge for confirming an account change (email,
        // password, delete) says so in the wallet, and can only be spent on
        // that change. Needs bcc-core with purpose-bound challenges; an older
        // core would issue a plain "verify your wallet" message instead, so
        // refuse rather than ask the member to sign the wrong words.
        $purpose = (string) ($request->get_param('purpose') ?? '');
        if ($purpose === '') {
            $purpose = \BCC\Trust\Core\REST\AccountCredentialCheck::PURPOSE_VERIFY;
        }
        if (!\BCC\Trust\Core\REST\AccountCredentialCheck::isAuthedPurpose($purpose)) {
            return ApiResponse::error('bcc_invalid_request', 'Unknown purpose.', 422);
        }
        if ($purpose !== \BCC\Trust\Core\REST\AccountCredentialCheck::PURPOSE_VERIFY
            && !\BCC\Trust\Core\REST\AccountCredentialCheck::coreHasPurposes()
        ) {
            return ApiResponse::error('bcc_unavailable', 'Confirming with a wallet is not available yet. Please try again later.', 503);
        }
        // Only for a wallet about to be added. A wallet that is linked already
        // proves itself in whatever form it was stored: with a confirm_* text
        // for an account change, and with this ordinary one for a first
        // recovery email (RecoveryEmailEndpoint). So the member's own link on
        // this chain gets the text; a lookup that fails reads as "not linked".
        // The text adds nothing by itself: walletLink() asks for the form again.
        if ($purpose === \BCC\Trust\Core\REST\AccountCredentialCheck::PURPOSE_VERIFY
            && WalletAddressValidator::chainForm($walletAddress, $chain) !== WalletAddressValidator::FORM_OWN
            && !WalletRepository::exists($userId, (int) $chain->id, $walletAddress)
        ) {
            $refusal = self::refuseForeignForm($walletAddress, $chain);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        $challenge = WalletIdentityService::generateChallenge(
            $userId,
            $chainSlug,
            $chainId,
            $walletAddress,
            $purpose
        );

        $response = ApiResponse::ok([
            'purpose'        => $purpose,
            'nonce'          => $challenge['nonce'],
            'message'        => $challenge['message'],
            'chain_slug'     => $challenge['chain_slug'],
            'chain_id'       => $challenge['chain_id'],
            'wallet_address' => $challenge['wallet_address'],
            'expires_at'     => AuthSupport::toIso8601($challenge['expires_at']),
        ]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    public function walletLink(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        if (!\BCC\Core\Security\Throttle::allow('wallet_verify', AuthSupport::VERIFY_RATE_LIMIT, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $walletAddress = (string) $request->get_param('wallet_address');
        $signature     = wp_strip_all_tags(wp_unslash((string) $request->get_param('signature')));
        $walletType    = (string) $request->get_param('wallet_type');
        $label         = (string) $request->get_param('label');
        $extraParam    = $request->get_param('extra');
        $extra         = is_array($extraParam) ? $extraParam : [];

        if ($walletAddress === '' || $signature === '') {
            return ApiResponse::error('bcc_invalid_request', 'wallet_address and signature are required.', 400);
        }

        // Peek (non-destructive) to resolve chain. The atomic consume
        // happens inside verifyAndLink — peek+verify is race-safe per
        // WalletIdentityService::peekChallenge's contract.
        $challenge = WalletIdentityService::peekChallenge($userId, $walletAddress);
        if ($challenge === null) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'Challenge not found or expired. Please request a new nonce.',
                400
            );
        }

        $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getById((int) ($challenge['chain_id'] ?? 0));
        if ($chain === null) {
            return ApiResponse::error('bcc_invalid_request', 'Chain not found.', 400);
        }

        $refusal = self::refuseForeignForm($walletAddress, $chain);
        if ($refusal !== null) {
            return $refusal;
        }

        // Signature first: "already linked" is only said to a caller who has
        // proved that the wallet is theirs. Everyone else gets the answer
        // verifyAndLink() gives below, whoever the wallet belongs to.
        $mine = WalletRepository::exists($userId, (int) $chain->id, $walletAddress);
        if ($mine || WalletRepository::existsForOtherUser($userId, (int) $chain->id, $walletAddress)) {
            $refusal = self::spendAndVerify($userId, $chain, $walletAddress, $signature, $extra);
            if ($refusal !== null) {
                return ApiResponse::error('bcc_forbidden', $refusal, 403);
            }
            return ApiResponse::error(
                'bcc_conflict',
                $mine ? 'This wallet is already linked to your account.' : 'This wallet is already linked to another account.',
                409
            );
        }

        $result = WalletIdentityService::verifyAndLink(
            WalletVerificationRequest::fromArray([
                'userId'        => $userId,
                'chainSlug'     => (string) $chain->slug,
                'chainType'     => (string) $chain->chain_type,
                'chainId'       => (int) $chain->id,
                'walletAddress' => $walletAddress,
                'signature'     => $signature,
                'extra'         => $extra,
                'walletType'    => $walletType !== '' ? $walletType : 'user',
                'label'         => $label,
            ])
        );

        if (!$result['success']) {
            return ApiResponse::error('bcc_forbidden', $result['message'], 403);
        }

        // For Polkadot, swap to canonical prefix-0 SS58 (set by the
        // verifier inside verifyAndLink) so audit log, security email,
        // and the response all reflect the address that was actually
        // stored. Other chains pass through.
        if ((string) $chain->chain_type === 'polkadot' && \BCC\Core\Crypto\PolkadotSignatureVerifier::$lastCanonicalAddress !== null) {
            $walletAddress = \BCC\Core\Crypto\PolkadotSignatureVerifier::$lastCanonicalAddress;
        }

        Logger::audit('wallet_connected', [
            'user_id' => $userId,
            'chain'   => $chain->slug,
            'address' => $walletAddress,
            'via'     => 'rest',
        ]);

        // DB audit trail (separate from the bcc-core filesystem Logger above).
        // The filesystem log is for ops grep; the DB row is for admin queries
        // and incident review. We persist both so a missing filesystem rotation
        // does not lose the record, and the DB row drives admin tooling.
        AuditLogger::log('wallet_linked', $result['wallet_link_id'], [
            'chain'   => (string) $chain->slug,
            'via'     => 'rest',
        ], 'wallet', $userId);

        // Side-channel security notification: linking a wallet broadens
        // the auth surface (the wallet can now be used to sign in). Tell
        // the user out-of-band so a session-hijack-then-link attack is
        // detectable. Best-effort; never throws.
        AccountSecurityMailer::walletLinked(
            $userId,
            (string) $chain->slug,
            $walletAddress
        );

        $response = ApiResponse::ok([
            'wallet_link_id' => $result['wallet_link_id'],
            'chain_slug'     => (string) $chain->slug,
            'chain_name'     => (string) $chain->name,
            'address'        => $walletAddress,
            'address_short'  => WalletAddressValidator::shorten($walletAddress),
            'wallet_type'    => $walletType !== '' ? $walletType : 'user',
            'verified'       => true,
        ]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * The answer when $walletAddress must not be ADDED to $chain, or null
     * when it may. See WalletAddressValidator::chainForm().
     *
     * Never ask this at walletNonce() or walletLogin(): signing in only looks
     * up a link that exists, and one stored in another chain's form before
     * this rule may be a member's only way in.
     */
    private static function refuseForeignForm(string $walletAddress, object $chain): ?WP_REST_Response
    {
        $form = WalletAddressValidator::chainForm($walletAddress, $chain);
        if ($form === WalletAddressValidator::FORM_OWN) {
            return null;
        }
        if ($form === WalletAddressValidator::FORM_FOREIGN) {
            return ApiResponse::error('bcc_invalid_request', 'Invalid wallet address format.', 400);
        }

        Logger::error('[bcc-trust] wallet not added: the address prefix stored for this chain is missing or wrong', [
            'chain' => (string) ($chain->slug ?? ''),
        ]);
        $response = ApiResponse::error('bcc_unavailable', "We couldn't link your wallet. Please try again.", 503);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /** GET /auth/wallet-nonce: the text all requests for this address share. */
    public function walletNonce(WP_REST_Request $request): WP_REST_Response
    {
        return self::noStore(self::signInText($request, false));
    }

    /** POST /auth/wallet-nonce: a text of its own, named by its `nonce`. */
    public function walletOwnNonce(WP_REST_Request $request): WP_REST_Response
    {
        return self::noStore(self::signInText($request, true));
    }

    private static function signInText(WP_REST_Request $request, bool $own): WP_REST_Response
    {
        // IP-bucketed throttle (Throttle::allow buckets unauthenticated
        // callers by client IP). The authed sibling (/auth/nonce) uses a
        // user-keyed bucket; the two routes therefore never starve each
        // other under a partial DoS. GET and POST count together.
        if (!\BCC\Core\Security\Throttle::allow('wallet_nonce_anon', AuthSupport::WALLET_NONCE_RATE_LIMIT, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please wait.', 429);
        }

        $chainSlug     = (string) $request->get_param('chain_slug');
        $walletAddress = (string) $request->get_param('wallet_address');

        if ($chainSlug === '' || $walletAddress === '') {
            return ApiResponse::error('bcc_invalid_request', 'chain_slug and wallet_address are required.', 400);
        }

        $chainId = \BCC\Core\ServiceLocator::resolveChainRead()->resolveId($chainSlug);
        if ($chainId === null) {
            return ApiResponse::error('bcc_invalid_request', 'Unsupported chain.', 400);
        }

        $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getById($chainId);
        if ($chain === null) {
            return ApiResponse::error('bcc_invalid_request', 'Chain not found.', 400);
        }

        if (!WalletAddressValidator::validate($walletAddress, (string) $chain->chain_type)) {
            return ApiResponse::error('bcc_invalid_request', 'Invalid wallet address format.', 400);
        }

        $challenge = $own
            ? WalletIdentityService::issueOwnSignInText($chainSlug, $chainId, $walletAddress)
            : WalletIdentityService::generateAnonymousChallenge($chainSlug, $chainId, $walletAddress);
        if ($challenge === null) {
            // Not stored, so it could never be used.
            Logger::error('[bcc-trust] wallet-nonce: the sign-in text could not be stored', ['chain' => $chainSlug]);
            return ApiResponse::error('bcc_unavailable', 'Temporary database error — please try again in a moment.', 503);
        }

        return ApiResponse::ok([
            'nonce'          => $challenge['nonce'],
            'message'        => $challenge['message'],
            'chain_slug'     => $challenge['chain_slug'],
            'chain_id'       => $challenge['chain_id'],
            'wallet_address' => $challenge['wallet_address'],
            'expires_at'     => AuthSupport::toIso8601($challenge['expires_at']),
        ]);
    }

    /** Nothing these routes answer may be kept by a cache, refusals included. */
    private static function noStore(WP_REST_Response $response): WP_REST_Response
    {
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * The code of an own text (POST /auth/wallet-nonce) sent with a sign-in or
     * sign-up. Null ONLY when the field is absent: that is a website that
     * doesn't send it yet, and the shared text is used. A field that is there
     * but holds something else answers '' and is refused like an unknown code;
     * it never falls back. So the field has no declared type (WordPress would
     * answer a wrong one in its own words), and it is taken from the body
     * only.
     */
    private static function ownCode(WP_REST_Request $request): ?string
    {
        if (!$request->has_param('nonce')) {
            return null;
        }
        $code = ($request->get_json_params() ?? $request->get_body_params())['nonce'] ?? null;

        return is_string($code) ? $code : '';
    }

    /**
     * The texts a signature may be checked against. With a code: that one
     * text, with this try already counted, or nothing. Without: the shared
     * ones, and a log line so we can see when nobody uses this way any more.
     *
     * @return list<array<string, mixed>>
     */
    private static function textsToCheck(?string $code, string $walletAddress, string $route): array
    {
        if ($code !== null) {
            $text = WalletIdentityService::countOwnSignInTry($code, $walletAddress, AuthSupport::WALLET_LOGIN_CHALLENGE_MAX_FAILURES);

            return $text === null ? [] : [$text];
        }

        $texts = WalletIdentityService::peekAnonymousChallenges($walletAddress);
        if ($texts !== []) {
            Logger::info('[bcc-trust] wallet sign-in text without a code', ['route' => $route]);
        }

        return $texts;
    }

    /** Use up the text a signature was right for. False: somebody else did, go no further. */
    private static function useUpText(?string $code, string $walletAddress, int $chainId): bool
    {
        $text = $code === null
            ? WalletIdentityService::consumeAnonymousChallenge($walletAddress, $chainId)
            : WalletIdentityService::consumeOwnSignInText($code, $walletAddress, $chainId);

        return $text !== null;
    }

    /** One answer for every reason a text can't be used. */
    private static function textGone(): WP_REST_Response
    {
        return ApiResponse::error(
            'bcc_invalid_request',
            'Challenge not found or expired. Please request a new nonce.',
            400
        );
    }

    public function walletLogin(WP_REST_Request $request): WP_REST_Response
    {
        return self::noStore(self::signIn($request));
    }

    private static function signIn(WP_REST_Request $request): WP_REST_Response
    {
        $walletAddress = (string) $request->get_param('wallet_address');
        $signature     = wp_strip_all_tags(wp_unslash((string) $request->get_param('signature')));
        $extraParam    = $request->get_param('extra');
        $extra         = is_array($extraParam) ? $extraParam : [];

        if ($walletAddress === '' || $signature === '') {
            return ApiResponse::error('bcc_invalid_request', 'wallet_address and signature are required.', 400);
        }

        // F-25: VERIFY BEFORE CONSUMING. Anyone can request a nonce for any
        // address, so consuming first let a junk request burn the challenge a
        // wallet owner was about to sign. The live challenges for this address
        // (at most one per chain) are read without consuming; the signature
        // picks the one it was made for; only that one is consumed —
        // atomically, so a replay or a concurrent duplicate still loses. Chain
        // metadata comes from the stored challenge, never caller input.
        // With a code there is one candidate, and its try is counted here.
        $code       = self::ownCode($request);
        $candidates = self::textsToCheck($code, $walletAddress, 'login');
        if ($candidates === []) {
            return self::textGone();
        }

        // Throttle per WALLET (+ a route-wide ceiling), BEFORE the CPU-bound
        // signature verification (F-123). Not per IP: this route is called
        // server-side by the frontend, so every request shares one IP. Keyed
        // on the address alone (F-25): the chain is only known once a
        // signature verifies. Placed AFTER the live-challenge check, so a bare
        // junk request touches no bucket. Lower-casing makes case-distinct
        // base58/SS58 addresses share a bucket: fail-closed, never looser.
        //
        // Both buckets count COMPLETED sign-ins only. A refused call is not
        // recorded (countDenied = false), and every other exit that does not
        // sign someone in gives both slots back below: a signature that
        // verifies against none of the address's challenges, a challenge
        // already consumed, and (security review of #708) a VALID signature
        // from a wallet no account uses, or an account with no handle.
        // Otherwise anyone could spend one wallet's 5/min, or the whole
        // route's 300/min and lock every wallet out, with junk signatures or
        // with real ones from throwaway wallets. The bound on junk is the
        // per-challenge cap below; on throwaway wallets, the nonce route's
        // own limits.
        $identity = strtolower($walletAddress);
        if (!AuthSupport::allowIdentityAttempt(
            'wallet_login',
            $identity,
            AuthSupport::WALLET_LOGIN_RATE_LIMIT,
            AuthSupport::WALLET_LOGIN_GLOBAL_LIMIT,
            false
        )) {
            return ApiResponse::error('bcc_rate_limited', 'Too many login attempts.', 429);
        }

        if ($code === null) {
            $candidates = self::candidatesUnderAttemptCap($candidates, $walletAddress);
        }
        if ($candidates === []) {
            AuthSupport::releaseIdentityAttempt('wallet_login', $identity);
            return self::textGone();
        }

        $match = self::verifiedCandidate($candidates, $walletAddress, $signature, $extra);
        if ($match === null) {
            AuthSupport::releaseIdentityAttempt('wallet_login', $identity);
            if ($code !== null) {
                Logger::warning('[bcc-trust] wallet-login signature invalid, own text');
                return ApiResponse::error('bcc_signature_invalid', 'Signature verification failed.', 401);
            }
            self::recordFailedSignature($candidates, $walletAddress);
            Logger::warning('[bcc-trust] wallet-login signature invalid', [
                'address'    => $walletAddress,
                'candidates' => count($candidates),
            ]);
            return ApiResponse::error('bcc_signature_invalid', 'Signature verification failed.', 401);
        }
        [, $chain] = $match;

        if (!self::useUpText($code, $walletAddress, (int) $chain->id)) {
            // Replayed, or a concurrent request with the same signature won
            // (and that one is the sign-in that counts).
            AuthSupport::releaseIdentityAttempt('wallet_login', $identity);
            return self::textGone();
        }

        // For Polkadot, swap to the canonical prefix-0 SS58 form. The
        // row was stored under the canonical at signup time, so a user
        // logging in with their wallet rendering in prefix 42 (Polkadot.js
        // "Substrate" default) still finds it. Other chains pass through.
        if ((string) $chain->chain_type === 'polkadot' && \BCC\Core\Crypto\PolkadotSignatureVerifier::$lastCanonicalAddress !== null) {
            $walletAddress = \BCC\Core\Crypto\PolkadotSignatureVerifier::$lastCanonicalAddress;
        }

        // Resolve the BCC user this wallet is bound to. The
        // (chain, address) pair is constrained to one user by the
        // application layer (every link path checks existsForOtherUser).
        $userId = WalletRepository::findUserIdByAddress((int) $chain->id, $walletAddress);
        if ($userId === 0) {
            // No account is linked — frontend should route the user to
            // /signup (or the wallet-signup flow) with the wallet
            // pre-attached. Per Decision B(a) we surface this as a
            // distinct, recoverable code rather than auto-promoting.
            AuthSupport::releaseIdentityAttempt('wallet_login', $identity);
            return ApiResponse::error(
                'bcc_wallet_not_linked',
                'No account is linked to this wallet.',
                404
            );
        }

        $handle = (string) get_user_meta($userId, HandleService::META_HANDLE, true);
        if ($handle === '') {
            // Mirrors /auth/login: a missing handle means the account
            // was created outside the BCC signup flow. Per §B6 the JWT
            // contract requires a handle — fail loud so the frontend
            // can route through a handle-claim surface.
            AuthSupport::releaseIdentityAttempt('wallet_login', $identity);
            return ApiResponse::error(
                'bcc_invalid_state',
                'Account is missing a handle — set one before logging in.',
                409
            );
        }

        // JWT only, identical to /auth/login: no WordPress auth cookie (see
        // SessionController::logoutEverywhere).
        wp_set_current_user($userId);

        $token = JwtToken::encodeNewSession($userId, $handle);

        Logger::audit('user_login', [
            'user_id' => $userId,
            'handle'  => $handle,
            'via'     => 'wallet',
            'chain'   => (string) $chain->slug,
        ]);

        do_action('bcc_user_login', $userId);

        return ApiResponse::ok([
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
        ]);
    }

    public function walletSignup(WP_REST_Request $request): WP_REST_Response
    {
        return self::noStore(self::signUp($request));
    }

    private static function signUp(WP_REST_Request $request): WP_REST_Response
    {
        if (!\BCC\Core\Security\Throttle::allow('wallet_signup', AuthSupport::WALLET_SIGNUP_RATE_LIMIT, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many signups. Please wait.', 429);
        }

        $walletAddress = (string) $request->get_param('wallet_address');
        $signature     = wp_strip_all_tags(wp_unslash((string) $request->get_param('signature')));
        $handle        = strtolower(trim((string) $request->get_param('handle')));
        $displayName   = AuthSupport::sanitizePublicDisplayName((string) $request->get_param('display_name'));
        $emailRaw      = trim((string) $request->get_param('email'));
        $extraParam    = $request->get_param('extra');
        $extra         = is_array($extraParam) ? $extraParam : [];

        if ($walletAddress === '' || $signature === '') {
            return ApiResponse::error('bcc_invalid_request', 'wallet_address and signature are required.', 400);
        }

        // Validate handle BEFORE consuming the challenge so a cheap
        // reject doesn't burn the user's nonce. Same rules as /auth/signup.
        $handleService = Plugin::instance()->handleService();
        $err = $handleService->validate($handle);
        if ($err !== null) {
            return ApiResponse::error($err, AuthSupport::handleErrorMessage($err), 422);
        }
        if (!$handleService->isAvailable($handle)) {
            return ApiResponse::error('bcc_conflict', 'That handle is already taken.', 409);
        }

        // F-25: verify BEFORE consuming (see walletLogin). The signature picks
        // the live challenge it was made for, which also resolves the chain;
        // nothing is consumed until every cheap check below has passed.
        $code       = self::ownCode($request);
        $candidates = self::textsToCheck($code, $walletAddress, 'signup');
        if ($candidates === []) {
            return self::textGone();
        }

        $match = self::verifiedCandidate($candidates, $walletAddress, $signature, $extra);
        if ($match === null) {
            Logger::warning(
                '[bcc-trust] wallet-signup signature invalid' . ($code !== null ? ', own text' : ''),
                $code !== null ? [] : ['address' => $walletAddress, 'candidates' => count($candidates)]
            );
            return ApiResponse::error('bcc_signature_invalid', 'Signature verification failed.', 401);
        }
        [, $chain] = $match;

        if (!WalletAddressValidator::validate($walletAddress, (string) $chain->chain_type)) {
            return ApiResponse::error('bcc_invalid_request', 'Invalid wallet address format.', 400);
        }

        // Nothing is consumed yet, and no account exists.
        $refusal = self::refuseForeignForm($walletAddress, $chain);
        if ($refusal !== null) {
            return $refusal;
        }

        // Fast-path collision check: if the wallet is already linked to
        // anyone, fail before we mint a WP user. The atomic serializer
        // is still the wallet_links UNIQUE — see the rollback path
        // below for the lost-race case.
        if (WalletRepository::existsForOtherUser(0, (int) $chain->id, $walletAddress)) {
            return ApiResponse::error(
                'bcc_wallet_already_linked',
                'This wallet is already linked to an account. Sign in with your wallet instead.',
                409
            );
        }

        // Email handling per Decision A(a): caller-supplied email if
        // present (validated), otherwise a deterministic placeholder
        // keyed by the wallet address. Deterministic so retries don't
        // sprinkle unique placeholder addresses across wp_users on
        // partial-failure reattempts (the only collision class then is
        // an orphaned WP user from a prior signup whose wallet-link
        // step failed — handled below by rolling back wp_insert_user
        // on link failure).
        // F-294: a typed address is held PENDING (PendingEmailService::
        // META_PENDING_SIGNUP_EMAIL) and user_email is the wallet placeholder
        // until the code or link proves the inbox. An unverified address in
        // user_email reserved it against its real owner (user_email is
        // UNIQUE) with nothing able to reclaim it.
        $typedEmail = '';
        if ($emailRaw !== '') {
            $typedEmail = sanitize_email($emailRaw);
            // F-458: the reserved placeholder domain is refused too.
            if (!\BCC\Trust\Core\Services\AccountRecoveryService::isUsableEmail($typedEmail)) {
                return ApiResponse::error('bcc_invalid_request', 'Email is not a valid format.', 400);
            }
        }

        // Placeholder derivation keys on wp_salt('auth'). If the salt
        // is unreadable it throws — and we fail closed HERE, which is
        // BEFORE the nonce is consumed (just below) and BEFORE any WP
        // user is minted (further below). So a misconfigured salt can
        // never leave a half-created account or a spent nonce behind.
        // Logs the chain only, never the address.
        try {
            $email = AuthSupport::placeholderEmailForWallet($walletAddress);
        } catch (\RuntimeException $e) {
            Logger::error(
                '[bcc-trust] wallet-signup: cannot mint placeholder email (auth salt unavailable)',
                ['chain' => (string) $chain->slug]
            );
            return ApiResponse::error(
                'bcc_internal_error',
                'Account creation is temporarily unavailable. Please try again later.',
                500
            );
        }

        // Point of no return for the nonce: consume the challenge the
        // signature verified against (above). Null = replayed, or a concurrent
        // request with the same signature won.
        // F-294: an address that is already taken fails at wp_insert_user
        // below — AFTER this challenge is spent — so the user had to sign
        // again just to be told. Checked here instead: after the signature
        // verified (no wallet proof, no address probe), before the consume.
        // The race (taken between here and the insert) still 409s below.
        if ($typedEmail !== '' && email_exists($typedEmail) !== false) {
            return ApiResponse::error('bcc_conflict', 'An account with that email already exists.', 409);
        }

        if (!self::useUpText($code, $walletAddress, (int) $chain->id)) {
            return self::textGone();
        }

        // For Polkadot, swap to the canonical prefix-0 SS58 form so the
        // wallet_links INSERT below dedups by underlying public key.
        // Same key signed up via prefix-42 (Polkadot.js "Substrate"
        // default) and prefix-0 (Polkadot mainnet) lands on the same
        // row. Other chains pass through unchanged.
        if ((string) $chain->chain_type === 'polkadot' && \BCC\Core\Crypto\PolkadotSignatureVerifier::$lastCanonicalAddress !== null) {
            $walletAddress = \BCC\Core\Crypto\PolkadotSignatureVerifier::$lastCanonicalAddress;
        }

        // Mint the WP user. Random unguessable password — caller
        // authenticates via wallet from now on; the standard "lost
        // your password" flow is the recovery path if they later want
        // an email/password fallback.
        $login    = AuthSupport::deriveLogin($handle);
        $password = wp_generate_password(64, true, true);

        $userId = \BCC\Trust\Core\Services\AccountRecoveryService::createAccount([
            'user_login'   => $login,
            'user_email'   => $email,
            'user_pass'    => $password,
            'display_name' => $displayName !== '' ? $displayName : $handle,
            'role'         => 'subscriber',
            // Core saves meta_input BEFORE firing user_register, so the
            // handle-assignment hook in Plugin.php sees the chosen handle
            // and leaves it alone.
            'meta_input'   => [
                HandleService::META_HANDLE => $handle,
            ],
        ], false); // the password above is random and never shown

        if (is_wp_error($userId)) {
            $code = $userId->get_error_code();
            if ($code === 'existing_user_login' || AuthSupport::isDuplicateKeyError($userId)) {
                // Race lost on handle uniqueness.
                return ApiResponse::error('bcc_conflict', 'That handle is already taken.', 409);
            }
            if ($code === 'existing_user_email') {
                // user_email is always the placeholder now (F-294), so this
                // is this wallet's own orphaned row, not someone's address.
                return ApiResponse::error('bcc_conflict', 'Account creation failed; contact support.', 409);
            }
            Logger::error('[bcc-trust] wallet-signup wp_insert_user failed', [
                'code'  => $code,
                'error' => $userId->get_error_message(),
            ]);
            return ApiResponse::error('bcc_internal_error', 'Failed to create account.', 500);
        }

        $userIdInt = (int) $userId;
        update_user_meta($userIdInt, HandleService::META_HANDLE, $handle);

        // The email is NOT verified: it is either a placeholder or an address
        // the caller typed, and a wallet signature proves nothing about who
        // owns that inbox. Never '1' here — OAuth sign-in links by email only
        // into a '1' account, so marking an unproven address verified let an
        // attacker sign up with a victim's address and receive the victim's
        // later Google sign-in. '0' does not affect this user: they sign in
        // with their wallet, not the password gate in login(). The
        // verification email (real addresses only) is sent once the wallet
        // link below commits — see startWalletSignupEmailVerification().
        AuthSupport::markSignupAwaitingEmail($userIdInt);
        if ($typedEmail !== '') {
            update_user_meta($userIdInt, \BCC\Trust\Core\Services\PendingEmailService::META_PENDING_SIGNUP_EMAIL, $typedEmail);
        }

        // Link the wallet via the canonical write contract. If this
        // fails (concurrent signup race claimed the same wallet between
        // our existsForOtherUser check and here), roll back the
        // wp_insert_user so we don't leave an orphan blocking retries.
        $walletLinkId = ServiceLocator::resolveWalletLinkWrite()->linkWallet(
            $userIdInt,
            (string) $chain->slug,
            $walletAddress,
            0,
            'user',
            ''
        );

        if (!$walletLinkId) {
            if (!function_exists('wp_delete_user')) {
                require_once ABSPATH . 'wp-admin/includes/user.php';
            }
            wp_delete_user($userIdInt);

            // F-294: say "already linked" only when it IS (someone else's
            // link won the race). Any other link failure used to say so too,
            // and the wallet sign-in it pointed to then answered
            // bcc_wallet_not_linked. The account above is gone, so any
            // matching row belongs to someone else. A failed read reads as
            // "not linked": the retryable answer.
            $linkedElsewhere = WalletRepository::existsForOtherUser(0, (int) $chain->id, $walletAddress);

            Logger::warning('[bcc-trust] wallet-signup link failed; rolled back user', [
                'chain'            => (string) $chain->slug,
                'address'          => $walletAddress,
                'linked_elsewhere' => $linkedElsewhere,
            ]);

            if ($linkedElsewhere) {
                return ApiResponse::error(
                    'bcc_wallet_already_linked',
                    'This wallet is already linked to an account. Sign in with your wallet instead.',
                    409
                );
            }
            return ApiResponse::error(
                'bcc_unavailable',
                "We couldn't link your wallet. Please try again.",
                503
            );
        }

        // F-253: remember WHICH link this account was created with — the
        // only wallet its signup-wallet exception (adding the first recovery
        // email right after sign-up) can ever apply to.
        update_user_meta(
            $userIdInt,
            \BCC\Trust\Core\Services\AccountRecoveryService::META_SIGNUP_WALLET_LINK,
            (string) (int) $walletLinkId
        );

        // Fire the canonical domain event so trust-engine and
        // onchain-signals seed scoring/holdings rows. Same action as
        // verifyAndLink, so listeners don't need to care which path the
        // link came from.
        do_action('bcc_wallet_verified', $userIdInt, (string) $chain->slug, $walletAddress);

        // The account is now committed (the link-race rollback above can no
        // longer delete it), so it is safe to mail.
        AuthSupport::startWalletSignupEmailVerification($userIdInt, $typedEmail !== '' ? $typedEmail : $email);

        // Bearer only, no WordPress auth cookie (see
        // SessionController::logoutEverywhere).
        wp_set_current_user($userIdInt);

        $token = JwtToken::encodeNewSession($userIdInt, $handle);

        Logger::audit('user_signup', [
            'user_id' => $userIdInt,
            'handle'  => $handle,
            'via'     => 'wallet',
            'chain'   => (string) $chain->slug,
        ]);

        do_action('bcc_user_signup', $userIdInt, $handle);

        return ApiResponse::ok([
            'user_id'          => $userIdInt,
            'handle'           => $handle,
            'token'            => $token,
            'expires_in'       => AuthSupport::JWT_TTL_SECONDS,
            'token_type'       => 'Bearer',
            'in_good_standing' => AuthSupport::resolveInGoodStanding($userIdInt),
            // F-305: a suspended member signs in READ-ONLY; the client shows
            // the suspension notice from this flag. Every write gate refuses.
            'suspended'        => AuthSupport::resolveSuspended($userIdInt),
            'can_moderate'     => AuthSupport::resolveCanModerate($userIdInt),
        ], 201);
    }

    /**
     * The live anonymous challenge this signature was made for, with its
     * chain — or null when it verifies against none of them (F-25).
     *
     * At most one candidate per chain (WalletIdentityService stores them per
     * address + chain). Each is checked against its own STORED message with
     * its own chain's verifier; a candidate whose chain is gone or whose
     * message is empty is skipped. Returns on the first match, so
     * PolkadotSignatureVerifier::$lastCanonicalAddress still belongs to the
     * matching signature when the caller reads it.
     *
     * @param list<array<string, mixed>> $candidates
     * @param array<string, mixed>       $extra
     * @return array{0: array<string, mixed>, 1: ChainRow}|null
     */
    private static function verifiedCandidate(array $candidates, string $walletAddress, string $signature, array $extra): ?array
    {
        foreach ($candidates as $candidate) {
            $chain = \BCC\Core\ServiceLocator::resolveChainRead()->getById((int) ($candidate['chain_id'] ?? 0));
            $message = (string) ($candidate['message'] ?? '');
            if ($chain === null || $message === '') {
                continue;
            }
            if (WalletVerifier::verify((string) $chain->chain_type, $message, $signature, $walletAddress, $extra)) {
                return [$candidate, $chain];
            }
        }
        return null;
    }

    /**
     * Spend the member's challenge for this address and check the signature
     * against it, with nothing linked. Null when it verifies, else the same
     * words as WalletIdentityService::verifyAndLink(), so the two paths of
     * walletLink() can't be told apart.
     *
     * @phpstan-param ChainRow $chain
     * @param array<string, mixed> $extra
     */
    private static function spendAndVerify(int $userId, object $chain, string $walletAddress, string $signature, array $extra): ?string
    {
        $challenge = WalletIdentityService::consumeChallenge($userId, $walletAddress);
        // A newer challenge, for another chain, may have replaced the one
        // the chain was read from.
        if ($challenge === null
            || (int) ($challenge['chain_id'] ?? 0) !== (int) $chain->id
            || (string) ($challenge['chain_slug'] ?? '') !== (string) $chain->slug
        ) {
            return 'Challenge not found or expired. Please try again.';
        }

        $message = (string) ($challenge['message'] ?? '');
        if ($message === '') {
            return 'Challenge malformed.';
        }

        if (!WalletVerifier::verify((string) $chain->chain_type, $message, $signature, $walletAddress, $extra)) {
            Logger::warning('[WalletAuth] Signature verification failed', [
                'user_id' => $userId,
                'chain'   => (string) $chain->slug,
            ]);
            return 'Signature verification failed.';
        }

        return null;
    }

    /**
     * Wallet-login per-challenge cap, part 1: count every signature check
     * BEFORE verifying (the 2FA "L2" rule), so concurrent requests cannot
     * race past the cap. Correct attempts count too, so up to MAX-1 bad
     * signatures followed by the right one still sign in. A challenge already
     * over the cap is deleted without verifying.
     *
     * @param list<array<string, mixed>> $candidates
     * @return list<array<string, mixed>> the candidates still under the cap
     */
    private static function candidatesUnderAttemptCap(array $candidates, string $walletAddress): array
    {
        $kept = [];
        foreach ($candidates as $candidate) {
            if (\BCC\Core\Security\Throttle::allow(
                'wallet_login_attempt',
                AuthSupport::WALLET_LOGIN_CHALLENGE_MAX_FAILURES,
                AuthSupport::WALLET_LOGIN_CHALLENGE_WINDOW,
                'wallet_login_attempt:' . self::challengeIdentity($candidate, $walletAddress)
            )) {
                $kept[] = $candidate;
                continue;
            }
            self::dropChallenge($candidate, $walletAddress);
        }
        return $kept;
    }

    /**
     * Part 2: after a signature verified against none of the candidates,
     * count one failure per candidate; the MAX-th deletes that challenge, so
     * the owner's next /auth/wallet-nonce gets a fresh one at once. (F-25 pins
     * a live challenge, so a cap that only refused would hold the owner out
     * for its full 300 s.) Keyed on the challenge itself, so a fresh
     * challenge starts a fresh count.
     *
     * @param list<array<string, mixed>> $candidates
     */
    private static function recordFailedSignature(array $candidates, string $walletAddress): void
    {
        foreach ($candidates as $candidate) {
            if (!\BCC\Core\Security\Throttle::allow(
                'wallet_login_fail',
                AuthSupport::WALLET_LOGIN_CHALLENGE_MAX_FAILURES - 1,
                AuthSupport::WALLET_LOGIN_CHALLENGE_WINDOW,
                'wallet_login_fail:' . self::challengeIdentity($candidate, $walletAddress)
            )) {
                self::dropChallenge($candidate, $walletAddress);
            }
        }
    }

    /**
     * One live challenge: the address, its chain, and the challenge's own
     * nonce and message (a new challenge for the same address and chain gets
     * a new nonce, so it never inherits an old count).
     *
     * @param array<string, mixed> $candidate
     */
    private static function challengeIdentity(array $candidate, string $walletAddress): string
    {
        return substr(hash('sha256', implode("\n", [
            strtolower($walletAddress),
            (string) (int) ($candidate['chain_id'] ?? 0),
            (string) ($candidate['nonce'] ?? ''),
            (string) ($candidate['message'] ?? ''),
        ])), 0, 32);
    }

    /** @param array<string, mixed> $candidate */
    private static function dropChallenge(array $candidate, string $walletAddress): void
    {
        $chainId = (int) ($candidate['chain_id'] ?? 0);
        WalletIdentityService::consumeAnonymousChallenge($walletAddress, $chainId);
        Logger::audit('wallet_login_challenge_attempts_exhausted', ['chain_id' => $chainId]);
    }
}
