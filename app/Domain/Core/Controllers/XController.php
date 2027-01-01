<?php
/**
 * X (Twitter) Controller
 *
 * Thin HTTP adapter — validates requests, delegates all domain logic to
 * XVerificationService, and formats responses.
 *
 * @package BCC\Trust\Core
 * @subpackage Controllers
 * @version 1.0.0
 */

namespace BCC\Trust\Core\Controllers;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Exception;

use BCC\Trust\Core\Services\OAuthLinkCallback;
use BCC\Trust\Core\Services\OAuthLinkState;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Services\x\XOAuthService;
use BCC\Trust\Core\Services\x\XVerificationService;
use BCC\Trust\Core\Support\FrontendRedirect;

if (!defined('ABSPATH')) {
    exit;
}

class XController {

    /**
     * Register REST routes
     */
    public static function register_routes(): void {

        register_rest_route('bcc-trust/v1', '/x/auth', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'getAuthUrl'],
            'permission_callback' => [self::class, 'permission_check'],
        ]);

        register_rest_route('bcc-trust/v1', '/x/callback', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'handleCallback'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('bcc-trust/v1', '/x/complete', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'complete'],
            'permission_callback' => [self::class, 'permission_check'],
            'args'                => [
                'ticket' => ['required' => true, 'type' => 'string'],
            ],
        ]);

        // Open while suspended: the member's own connection, read only.
        // `/x/auth` is a GET too, but it starts a connection.
        register_rest_route('bcc-trust/v1', '/x/status', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'getStatus'],
            'permission_callback' => 'is_user_logged_in',
        ]);

        register_rest_route('bcc-trust/v1', '/x/disconnect', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'disconnect'],
            'permission_callback' => [self::class, 'permission_check'],
        ]);

        register_rest_route('bcc-trust/v1', '/x/verify-share', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'verifyShare'],
            'permission_callback' => [self::class, 'permission_check'],
        ]);
    }

    public static function permission_check(): bool {
        return \BCC\Core\Permissions\Permissions::restCallback();
    }

    /**
     * Return X OAuth authorisation URL.
     *
     * Accepts an optional `return_to` query parameter on the
     * BCC_FRONTEND_ORIGIN allowlist. Only its ORIGIN is kept: the callback
     * always lands on the fixed return page, so a caller never chooses the
     * page that receives the one-time ticket. The origin and the PKCE
     * verifier ride with the stored state, so the callback (which arrives
     * cross-origin from the provider) needs no cookie.
     */
    public static function getAuthUrl(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $oauth = new XOAuthService();
            if (!$oauth->isConfigured()) {
                return new WP_Error('x_not_configured', 'X OAuth not configured', ['status' => 500]);
            }

            $origin  = FrontendRedirect::originOf((string) $request->get_param('return_to'));
            $authUrl = (new XVerificationService())->getAuthUrl($origin);

            return new WP_REST_Response(['success' => true, 'data' => ['auth_url' => $authUrl]], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] ' . 'X API error', ['endpoint' => __FUNCTION__, 'exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }
    }

    /**
     * X OAuth callback. The provider redirect carries no bearer, so this never
     * links anything: it consumes the state, exchanges the code while it is
     * fresh (X's authorization code lives about 30 seconds), parks the result
     * and redirects the returning browser to the fixed return page with a
     * one-time ticket in the URL fragment. See OAuthLinkCallback and `complete`.
     */
    public static function handleCallback(WP_REST_Request $request): void {
        OAuthLinkCallback::send(self::callbackOutcome($request));
    }

    /**
     * The callback's decision, without the redirect (testable).
     *
     * @return array{url:string, headers:array<string,string>}
     */
    public static function callbackOutcome(WP_REST_Request $request): array {
        $code  = $request->get_param('code');
        $state = $request->get_param('state');

        return OAuthLinkCallback::resolve(
            'x',
            is_string($code) ? $code : null,
            is_string($state) ? $state : null,
            static function (int $userId, string $code, ?string $verifier): array {
                if ($verifier === null) {
                    throw new \BCC\Trust\Core\Exceptions\OAuthLinkException(\BCC\Trust\Core\Exceptions\OAuthLinkException::ERROR);
                }
                return (new XVerificationService())->exchange($code, $verifier);
            }
        );
    }

    /**
     * Finish the link: needs the bearer of the member who started it AND the
     * one-time ticket the returning browser received.
     */
    public static function complete(WP_REST_Request $request): WP_REST_Response|WP_Error {
        return OAuthLinkCallback::complete(
            'x',
            get_current_user_id(),
            $request->get_param('ticket'),
            static fn (int $userId, array $parked): array => (new XVerificationService())->bind($userId, $parked)
        );
    }

    /**
     * Lazy cleanup: an abandoned link must not leave an encrypted token in
     * user meta. Best effort; a status read never fails because of it.
     */
    private static function discardExpiredLink(int $userId): void {
        try {
            (new OAuthLinkState())->discardExpired('x', $userId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] OAuth link cleanup skipped', ['exception' => get_class($e), 'code' => $e->getCode()]);
        }
    }

    /**
     * Return X connection status for the current user
     */
    public static function getStatus(): WP_REST_Response|WP_Error {
        try {
            $userId     = get_current_user_id();
            $connection = (new XVerificationService())->getStatus($userId);
            self::discardExpiredLink($userId);

            if ($connection === null || $connection->x_username === null || $connection->x_username === '') {
                return new WP_REST_Response([
                    'success' => true,
                    'data'    => ['connected' => false],
                ], 200);
            }

            return new WP_REST_Response([
                'success' => true,
                'data'    => [
                    'connected'   => true,
                    'username'    => $connection->x_username,
                    'verified_at' => $connection->x_verified_at,
                    'last_synced' => $connection->x_last_synced,
                ],
            ], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] ' . 'X API error', ['endpoint' => __FUNCTION__, 'exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }
    }

    /**
     * Verify that the user shared their BCC profile on X.
     *
     * Uses the stored access token to search the user's recent tweets
     * for the site URL. On success, fires the share_x quest signal.
     */
    public static function verifyShare(): WP_REST_Response|WP_Error {
        try {
            if (!RateLimiter::allow('x_verify_share', 5, 60)) {
                return new WP_Error('bcc_rate_limited', 'Too many attempts. Please wait a minute.', ['status' => 429]);
            }

            $userId = get_current_user_id();

            // Check if quest is already completed
            $questService = \BCC\Trust\Core\Plugin::instance()->questProgressService();
            $progress     = $questService->getProgress($userId);
            if (!empty($progress['quests']['share_x']['done'])) {
                return new WP_REST_Response([
                    'success' => true,
                    'data'    => ['verified' => true, 'already_done' => true],
                ], 200);
            }

            // Fire the quest signal — QuestValidator::validateShareX performs the
            // authoritative X-API tweet-search and only persists the success meta
            // flag after a real match. Do NOT pre-set the meta here; doing so
            // short-circuits validation and lets any authenticated user claim
            // the share_x bonus without tweeting.
            do_action('bcc_trust_quest_signal', $userId, 'share_x');

            // Re-read progress to see whether the validator actually awarded it.
            $progress = $questService->getProgress($userId);
            $verified = !empty($progress['quests']['share_x']['done']);

            if (!$verified) {
                return new WP_Error(
                    'share_not_found',
                    'We could not find a recent tweet linking to this site from your connected X account. Please tweet and try again.',
                    ['status' => 400]
                );
            }

            return new WP_REST_Response([
                'success' => true,
                'data'    => ['verified' => true, 'message' => 'Thanks for sharing! Quest complete.'],
            ], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] verifyShare() error', ['exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'Verification failed. Please try again.', ['status' => 500]);
        }
    }

    /**
     * Disconnect X for the current user.
     *
     * CSRF protection: bearer JWT auth (the BearerAuth middleware that
     * runs before permission_check) is sufficient. The previous
     * `wp_verify_nonce('wp_rest')` check was incompatible with headless
     * bearer-only callers because they have no way to mint a wp_rest
     * nonce. permission_check enforces logged-in + not-suspended.
     */
    public static function disconnect(WP_REST_Request $request): WP_REST_Response|WP_Error {
        unset($request);
        try {
            $result = (new XVerificationService())->disconnect(get_current_user_id());

            return new WP_REST_Response([
                'success' => true,
                'data'    => ['disconnected' => true, 'username' => $result['username']],
            ], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] ' . 'X API error', ['endpoint' => __FUNCTION__, 'exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }
    }
}