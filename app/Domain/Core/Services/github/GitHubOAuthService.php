<?php
/**
 * GitHub OAuth Service
 *
 * Handles GitHub OAuth authentication flow
 *
 * @package BCC\Trust\Core
 * @subpackage GitHub
 * @version 2.3.1
 */

namespace BCC\Trust\Core\Services\github;

use BCC\Core\Http\SafeHttpClient;
use Exception;

if (!defined('ABSPATH')) {
    exit;
}

class GitHubOAuthService {

    private const AUTH_URL  = 'https://github.com/login/oauth/authorize';
    private const TOKEN_URL = 'https://github.com/login/oauth/access_token';

    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;

    /**
     * Constructor
     */
    public function __construct() {

        $this->clientId     = defined('BCC_GITHUB_CLIENT_ID') ? BCC_GITHUB_CLIENT_ID : '';
        $this->clientSecret = defined('BCC_GITHUB_CLIENT_SECRET') ? BCC_GITHUB_CLIENT_SECRET : '';
        $this->redirectUri  = rest_url('bcc-trust/v1/github/callback');

        if (defined('WP_DEBUG') && WP_DEBUG) {

            if (!$this->clientId) {
                \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust GitHub: Client ID missing', []);
            }

            if (!$this->clientSecret) {
                \BCC\Core\Log\Logger::error('[bcc-trust] ' . 'BCC Trust GitHub: Client Secret missing', []);
            }

        }
    }

    /**
     * Generate the GitHub OAuth authorization URL for a state that
     * OAuthLinkState::mint() already stored. The state is minted there (random,
     * hashed at rest, single use); this class only builds the URL.
     */
    public function getAuthUrl(string $state): string {

        $params = [
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri,
            'scope'         => 'read:user user:email read:org',
            'state'         => $state,
            'allow_signup'  => 'false'
        ];

        return self::AUTH_URL . '?' . http_build_query($params);
    }

    /**
     * Exchange authorization code for access token
     */
    public function getAccessToken(string $code): string {

        if (!$this->isConfigured()) {
            throw new Exception('GitHub OAuth credentials not configured');
        }

        if (!$code) {
            throw new Exception('Missing authorization code');
        }

        $response = SafeHttpClient::post(self::TOKEN_URL, [
            'body' => [
                'client_id'     => $this->clientId,
                'client_secret' => $this->clientSecret,
                'code'          => $code,
                'redirect_uri'  => $this->redirectUri
            ],
            'headers' => [
                'Accept' => 'application/json'
            ],
            'timeout' => 30
        ]);

        if (is_wp_error($response)) {
            throw new Exception(
                'GitHub token request failed: ' . $response->get_error_message()
            );
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!empty($data['error'])) {
            $msg = $data['error_description'] ?? $data['error'];
            throw new Exception('GitHub OAuth error: ' . $msg);
        }

        if (empty($data['access_token'])) {
            throw new Exception('No access token returned from GitHub');
        }

        return $data['access_token'];
    }

    /**
     * Check if OAuth is configured
     * 
     * @return bool
     */
    public function isConfigured(): bool {
        return !empty($this->clientId) && !empty($this->clientSecret);
    }
}