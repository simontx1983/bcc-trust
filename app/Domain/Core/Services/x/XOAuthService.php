<?php
/**
 * X (Twitter) OAuth Service
 *
 * Handles X OAuth 2.0 authentication flow with PKCE.
 *
 * @package BCC\Trust\Core
 * @subpackage X
 * @version 1.0.0
 */

namespace BCC\Trust\Core\Services\x;

use BCC\Core\Http\SafeHttpClient;
use Exception;

if (!defined('ABSPATH')) {
    exit;
}

class XOAuthService {

    private const AUTH_URL  = 'https://twitter.com/i/oauth2/authorize';
    private const TOKEN_URL = 'https://api.x.com/2/oauth2/token';

    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;

    public function __construct() {
        $this->clientId     = defined('BCC_X_CLIENT_ID') ? BCC_X_CLIENT_ID : '';
        $this->clientSecret = defined('BCC_X_CLIENT_SECRET') ? BCC_X_CLIENT_SECRET : '';
        $this->redirectUri  = rest_url('bcc-trust/v1/x/callback');

        if (defined('WP_DEBUG') && WP_DEBUG) {
            if (!$this->clientId) {
                \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust X: Client ID missing', []);
            }
            if (!$this->clientSecret) {
                \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust X: Client Secret missing', []);
            }
        }
    }

    /**
     * A fresh PKCE code verifier. The caller stores it with the state
     * (OAuthLinkState::mint) so the callback can exchange the code.
     */
    public function newCodeVerifier(): string {
        return $this->generateCodeVerifier();
    }

    /**
     * Generate the X OAuth 2.0 authorization URL with PKCE for a state that
     * OAuthLinkState::mint() already stored together with $codeVerifier.
     */
    public function getAuthUrl(string $state, string $codeVerifier): string {

        $params = [
            'response_type'         => 'code',
            'client_id'             => $this->clientId,
            'redirect_uri'          => $this->redirectUri,
            'scope'                 => 'users.read tweet.read offline.access',
            'state'                 => $state,
            'code_challenge'        => $this->generateCodeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ];

        return self::AUTH_URL . '?' . http_build_query($params);
    }

    /**
     * Exchange authorization code for access token using PKCE.
     *
     * @return array<string, mixed>
     */
    public function getAccessToken(string $code, string $codeVerifier): array {

        if (!$this->isConfigured()) {
            throw new Exception('X OAuth credentials not configured');
        }

        if (!$code) {
            throw new Exception('Missing authorization code');
        }

        if ($codeVerifier === '') {
            throw new Exception('Missing PKCE code verifier');
        }

        $response = SafeHttpClient::post(self::TOKEN_URL, [
            'body' => [
                'grant_type'    => 'authorization_code',
                'code'          => $code,
                'redirect_uri'  => $this->redirectUri,
                'client_id'     => $this->clientId,
                'code_verifier' => $codeVerifier,
            ],
            'headers' => [
                'Content-Type'  => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
            ],
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            throw new Exception('X token request failed: ' . $response->get_error_message());
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!empty($data['error'])) {
            $msg = $data['error_description'] ?? $data['error'];
            throw new Exception('X OAuth error: ' . $msg);
        }

        if (empty($data['access_token'])) {
            throw new Exception('No access token returned from X');
        }

        return $data;
    }

    /**
     * Exchange a stored refresh token for a fresh access token (OAuth2
     * `refresh_token` grant). X rotates the refresh token, so the response
     * carries a NEW refresh_token the caller must persist. Requires the
     * `offline.access` scope, which getAuthUrl() always requests.
     *
     * @return array<string, mixed> Raw token response (access_token,
     *                              refresh_token, expires_in, …).
     */
    public function refreshAccessToken(string $refreshToken): array {

        if (!$this->isConfigured()) {
            throw new Exception('X OAuth credentials not configured');
        }

        if ($refreshToken === '') {
            throw new Exception('Missing refresh token');
        }

        $response = SafeHttpClient::post(self::TOKEN_URL, [
            'body' => [
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id'     => $this->clientId,
            ],
            'headers' => [
                'Content-Type'  => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
            ],
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            throw new Exception('X token refresh failed: ' . $response->get_error_message());
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new Exception('X OAuth refresh: invalid response');
        }
        if (!empty($data['error'])) {
            throw new Exception('X OAuth refresh error: ' . ($data['error_description'] ?? $data['error']));
        }
        if (empty($data['access_token'])) {
            throw new Exception('No access token returned from X refresh');
        }

        return $data;
    }

    /**
     * Check if OAuth is configured.
     */
    public function isConfigured(): bool {
        return !empty($this->clientId) && !empty($this->clientSecret);
    }

    /*
    |--------------------------------------------------------------------------
    | PRIVATE HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * Generate a cryptographic random PKCE code verifier (43–128 chars).
     */
    private function generateCodeVerifier(): string {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Generate S256 code challenge from verifier.
     */
    private function generateCodeChallenge(string $verifier): string {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}