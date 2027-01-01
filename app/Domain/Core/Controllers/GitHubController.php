<?php
/**
 * GitHub Controller
 *
 * Thin HTTP adapter — validates requests, delegates all domain logic to
 * GitHubVerificationService, and formats responses. *
 * Logs carry an exception's class and code, never its message: provider
 * exception text can echo request details (codes, tokens, URLs, response
 * bodies). Security review, 2026-11-18.
 *
 * @package BCC\Trust\Core
 * @subpackage Controllers
 * @version 2.4.0
 */

namespace BCC\Trust\Core\Controllers;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Exception;

use BCC\Trust\Core\Services\OAuthLinkCallback;
use BCC\Trust\Core\Services\OAuthLinkState;
use BCC\Trust\Core\Services\github\GitHubOAuthService;
use BCC\Trust\Core\Services\github\GitHubVerificationService;
use BCC\Trust\Core\Support\FrontendRedirect;

if (!defined('ABSPATH')) {
    exit;
}

class GitHubController {

    /**
     * Register REST routes
     */
    public static function register_routes(): void {

        register_rest_route('bcc-trust/v1', '/github/auth', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'getAuthUrl'],
            'permission_callback' => [self::class, 'permission_check'],
        ]);

        register_rest_route('bcc-trust/v1', '/github/callback', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'handleCallback'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('bcc-trust/v1', '/github/complete', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'complete'],
            'permission_callback' => [self::class, 'permission_check'],
            'args'                => [
                'ticket' => ['required' => true, 'type' => 'string'],
            ],
        ]);

        // Open while suspended: the member's own connection, read only.
        // `/github/auth` is a GET too, but it starts a connection.
        register_rest_route('bcc-trust/v1', '/github/status', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'getStatus'],
            'permission_callback' => 'is_user_logged_in',
        ]);

        register_rest_route('bcc-trust/v1', '/github/disconnect', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'disconnect'],
            'permission_callback' => [self::class, 'permission_check'],
        ]);

        register_rest_route('bcc-trust/v1', '/github/refresh', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'refreshData'],
            'permission_callback' => [self::class, 'permission_check'],
        ]);
    }

    public static function permission_check(): bool {
        return \BCC\Core\Permissions\Permissions::restCallback();
    }

    /**
     * Return GitHub OAuth authorisation URL.
     *
     * Accepts an optional `return_to` query parameter on the
     * BCC_FRONTEND_ORIGIN allowlist. Only its ORIGIN is kept: the callback
     * always lands on the fixed return page, so a caller never chooses the
     * page that receives the one-time ticket.
     */
    public static function getAuthUrl(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $oauth = new GitHubOAuthService();
            if (!$oauth->isConfigured()) {
                return new WP_Error('github_not_configured', 'GitHub OAuth not configured', ['status' => 500]);
            }

            $origin  = FrontendRedirect::originOf((string) $request->get_param('return_to'));
            $authUrl = (new GitHubVerificationService())->getAuthUrl($origin);

            return new WP_REST_Response(['success' => true, 'data' => ['auth_url' => $authUrl]], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] ' . 'GitHub API error', ['endpoint' => __FUNCTION__, 'exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }
    }

    /**
     * GitHub OAuth callback. The provider redirect carries no bearer, so this
     * never links anything: it consumes the state, exchanges the code while it
     * is fresh, parks the result and redirects the returning browser to the
     * fixed return page with a one-time ticket in the URL fragment. See
     * OAuthLinkCallback and `complete`.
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
            'github',
            is_string($code) ? $code : null,
            is_string($state) ? $state : null,
            static fn (int $userId, string $code, ?string $verifier): array
                => (new GitHubVerificationService())->exchange($code)
        );
    }

    /**
     * Finish the link: needs the bearer of the member who started it AND the
     * one-time ticket the returning browser received.
     */
    public static function complete(WP_REST_Request $request): WP_REST_Response|WP_Error {
        return OAuthLinkCallback::complete(
            'github',
            get_current_user_id(),
            $request->get_param('ticket'),
            static fn (int $userId, array $parked): array => (new GitHubVerificationService())->bind($userId, $parked)
        );
    }

    /**
     * Lazy cleanup: an abandoned link must not leave an encrypted token in
     * user meta. Best effort; a status read never fails because of it.
     */
    private static function discardExpiredLink(int $userId): void {
        try {
            (new OAuthLinkState())->discardExpired('github', $userId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] OAuth link cleanup skipped', ['exception' => get_class($e), 'code' => $e->getCode()]);
        }
    }

    /**
     * Return GitHub connection status for the current user
     */
    public static function getStatus(): WP_REST_Response|WP_Error {
        try {
            $userId     = get_current_user_id();
            $connection = (new GitHubVerificationService())->getStatus($userId);
            self::discardExpiredLink($userId);

            if ($connection === null || $connection->github_username === null || $connection->github_username === '') {
                return new WP_REST_Response([
                    'success' => true,
                    'data'    => ['connected' => false],
                ], 200);
            }

            return new WP_REST_Response([
                'success' => true,
                'data'    => [
                    'connected'   => true,
                    'username'    => $connection->github_username,
                    'verified_at' => $connection->github_verified_at,
                    'last_synced' => $connection->github_last_synced,
                    'followers'   => $connection->github_followers,
                    'repos'       => $connection->github_public_repos,
                    'orgs'        => $connection->github_org_count,
                ],
            ], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] ' . 'GitHub API error', ['endpoint' => __FUNCTION__, 'exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }
    }

    /**
     * Disconnect GitHub for the current user.
     *
     * Bearer JWT auth via permission_check is the CSRF guard — the
     * previous wp_rest nonce check was incompatible with headless
     * bearer-only callers (they have no way to mint a wp_rest nonce).
     */
    public static function disconnect(WP_REST_Request $request): WP_REST_Response|WP_Error {
        unset($request);
        try {
            $result = (new GitHubVerificationService())->disconnect(get_current_user_id());

            return new WP_REST_Response([
                'success' => true,
                'data'    => ['disconnected' => true, 'username' => $result['username']],
            ], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] ' . 'GitHub API error', ['endpoint' => __FUNCTION__, 'exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }
    }

    /**
     * Refresh GitHub data for the current user. See ::disconnect for the
     * nonce-check-removal rationale.
     */
    public static function refreshData(WP_REST_Request $request): WP_REST_Response|WP_Error {
        unset($request);
        try {
            $result = (new GitHubVerificationService())->refresh(get_current_user_id());

            return new WP_REST_Response([
                'success' => true,
                'data'    => array_merge(['refreshed' => true], $result),
            ], 200);

        } catch (Exception $e) {
            \BCC\Core\Log\Logger::info('[bcc-trust] ' . 'GitHub API error', ['endpoint' => __FUNCTION__, 'exception' => get_class($e), 'code' => $e->getCode()]);
            return new WP_Error('bcc_internal', 'An unexpected error occurred. Please try again.', ['status' => 500]);
        }
    }
}
