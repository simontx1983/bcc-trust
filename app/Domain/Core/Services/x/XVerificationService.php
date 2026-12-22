<?php
/**
 * X (Twitter) Verification Service
 *
 * Orchestrates all X operations: connect, disconnect, status.
 * Controllers delegate here; this class owns all domain logic.
 *
 * @package BCC\Trust\Core
 * @subpackage X
 */

namespace BCC\Trust\Core\Services\x;

use Exception;
use BCC\Trust\Core\DTO\XConnectionDTO;
use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Repositories\XRepository;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\OAuthIdentity;
use BCC\Trust\Core\Services\OAuthLinkState;
use BCC\Trust\Core\Security\AuditLogger;

if (!defined('ABSPATH')) {
    exit;
}

class XVerificationService {

    private XOAuthService $oauthService;
    private XApiService   $apiService;
    private XScoreService $scoreService;
    private XRepository   $repository;

    public function __construct() {
        $this->oauthService = new XOAuthService();
        $this->apiService   = new XApiService();
        $this->scoreService = new XScoreService();
        $this->repository   = new XRepository();
    }

    /**
     * Return the X OAuth authorisation URL for the signed-in member.
     *
     * @param string|null $origin allowed frontend origin to return to (never a path)
     */
    public function getAuthUrl(?string $origin = null): string {
        $userId = get_current_user_id();
        if (!$userId) {
            throw new Exception('User must be logged in');
        }
        $verifier = $this->oauthService->newCodeVerifier();
        $state    = (new OAuthLinkState())->mint('x', $userId, $origin, $verifier);
        return $this->oauthService->getAuthUrl($state, $verifier);
    }

    /**
     * Return a usable X access token for a connected user, refreshing it
     * transparently when the stored one has expired.
     *
     * X access tokens live ~2h, so any stored-token API call made after that
     * (the share-X quest check is the only current one) would 401 without
     * this. When token_expires_at is past (5-min buffer) and a refresh token
     * exists, exchange it, persist the rotated set, and return the new token.
     *
     * @return string|null null when there is no connection, or when a refresh
     *                     was needed but failed (caller should treat as "not
     *                     currently usable" rather than crash).
     */
    public function getValidAccessToken(int $userId): ?string {
        $conn = $this->repository->getConnection($userId);
        if ($conn === null) {
            return null;
        }

        // Still fresh (with a safety buffer)? Use the stored token.
        if ($conn->x_token_expires_at !== null) {
            $expiresTs = strtotime($conn->x_token_expires_at . ' UTC');
            if ($expiresTs !== false && $expiresTs - 300 > time()) {
                return $conn->x_access_token_decrypted;
            }
        }

        // Expired or unknown expiry. Refresh if we can; otherwise fall back to
        // whatever is stored (best effort for pre-refresh-token legacy rows).
        $refresh = $conn->x_refresh_token_decrypted;
        if ($refresh === null || $refresh === '') {
            return $conn->x_access_token_decrypted;
        }

        try {
            $refreshed = $this->oauthService->refreshAccessToken($refresh);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('x_token_refresh_failed', [
                'user_id' => $userId,
                'message' => $e->getMessage(),
            ]);
            return null;
        }

        $newAccess = isset($refreshed['access_token']) && is_string($refreshed['access_token'])
            ? $refreshed['access_token']
            : '';
        if ($newAccess === '') {
            return null;
        }
        $newRefresh = isset($refreshed['refresh_token']) && is_string($refreshed['refresh_token'])
            ? $refreshed['refresh_token']
            : null;
        $expiresIn = isset($refreshed['expires_in']) && is_numeric($refreshed['expires_in'])
            ? (int) $refreshed['expires_in']
            : null;

        // The refreshed token is valid for this call even if it cannot be
        // stored (F-146: updateTokens fails closed when encryption is
        // unavailable). Log it and hand the token back rather than throw out
        // of a read path; the next call simply refreshes again.
        try {
            $this->repository->updateTokens($userId, $newAccess, $newRefresh, $expiresIn);
        } catch (\RuntimeException $e) {
            \BCC\Core\Log\Logger::error('x_token_refresh_not_stored', [
                'user_id' => $userId,
                'message' => $e->getMessage(),
            ]);
        }

        return $newAccess;
    }

    /**
     * Exchange the callback's code and read the profile, while the code is
     * fresh (X's authorization code lives about 30 seconds). Binds nothing:
     * the result is parked until the member completes the link with their
     * bearer and the ticket (see bind()).
     *
     * Fails closed: if no tier returns a real X account id and username,
     * nothing is linked (no placeholder identity).
     *
     * @return array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>}
     * @throws OAuthLinkException NO_ACCOUNT when X gives no real account
     */
    public function exchange(string $code, string $codeVerifier): array {
        if (!$code) {
            throw new Exception('Missing OAuth code');
        }

        // Returns the full token response, which may include id_token when the openid scope is granted.
        $tokenResponse = $this->oauthService->getAccessToken($code, $codeVerifier);

        $accessToken = $tokenResponse['access_token'] ?? '';
        if (!$accessToken) {
            throw new Exception('Failed to retrieve X access token');
        }

        // ── Extract user info (3-tier lookup) ────────────────────────────
        $xData = null;

        // Tier 1: OIDC id_token (free: no API call, decoded from JWT)
        if (!empty($tokenResponse['id_token'])) {
            $parts = explode('.', $tokenResponse['id_token']);
            if (count($parts) === 3) {
                $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
                if (!empty($claims['sub'])) {
                    $xData = [
                        'id'                => $claims['sub'],
                        'username'          => $claims['preferred_username'] ?? $claims['username'] ?? '',
                        'name'              => $claims['name'] ?? '',
                        'profile_image_url' => $claims['picture'] ?? '',
                        'email'             => $claims['email'] ?? null,
                    ];
                }
            }
        }

        // Tier 2: v2 API (requires paid tier)
        if (empty($xData['username'])) {
            try {
                $apiResult = $this->apiService->getUserData($accessToken);
                if (!empty($apiResult['username'])) {
                    $xData = $apiResult;
                    \BCC\Core\Log\Logger::info('x_verification_tier_succeeded', ['tier' => 'v2']);
                } else {
                    \BCC\Core\Log\Logger::warning('x_verification_tier_empty_response', ['tier' => 'v2']);
                }
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::warning('x_verification_tier_failed', [
                    'tier'      => 'v2',
                    'exception' => get_class($e),
                ]);
            }
        }

        // Tier 3: v1.1 API (may work on legacy apps)
        if (empty($xData['username'])) {
            try {
                $v1Data = $this->apiService->getUserDataV1Fallback($accessToken);
                if ($v1Data && !empty($v1Data['username'])) {
                    $xData = $v1Data;
                    \BCC\Core\Log\Logger::info('x_verification_tier_succeeded', ['tier' => 'v1.1']);
                }
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::warning('x_verification_tier_failed', [
                    'tier'      => 'v1.1',
                    'exception' => get_class($e),
                ]);
            }
        }

        // No placeholder identity: a connection without a real account id
        // cannot be told apart from another member's, and must not be stored.
        if (!self::isRealAccount($xData)) {
            \BCC\Core\Log\Logger::error('x_verification_no_real_account', [
                'note' => 'OAuth succeeded but no tier returned a numeric account id and a username; nothing is linked',
            ]);
            throw new OAuthLinkException(OAuthLinkException::NO_ACCOUNT);
        }

        $refreshToken = isset($tokenResponse['refresh_token']) && is_string($tokenResponse['refresh_token'])
            ? $tokenResponse['refresh_token']
            : null;
        $expiresIn = isset($tokenResponse['expires_in']) && is_numeric($tokenResponse['expires_in'])
            ? (int) $tokenResponse['expires_in']
            : null;

        return [
            'access_token'  => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in'    => $expiresIn,
            'profile'       => $xData,
        ];
    }

    /**
     * Bind a parked, exchanged result to the member who claimed it.
     *
     * Reads any previously-stored impact before overwriting it so the
     * page-score update is always idempotent (no double-counting).
     *
     * @param int $userId WordPress user ID: the bearer's member, never read from the provider redirect
     * @param array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>} $parked
     * @return array<string, mixed> username, email, trust_boost, fraud_reduction, user_id
     */
    public function bind(int $userId, array $parked): array {
        if (!$userId) {
            throw new Exception('Invalid user ID');
        }
        if (!get_userdata($userId)) {
            throw new Exception('User not found');
        }

        $xData = $parked['profile'];
        if (!self::isRealAccount($xData)) {
            throw new OAuthLinkException(OAuthLinkException::NO_ACCOUNT);
        }

        // Capture old impact BEFORE anything is overwritten
        $old_conn   = $this->repository->getConnection($userId);
        $old_impact = $old_conn !== null
            ? $old_conn->x_trust_boost - (float) $old_conn->x_fraud_reduction
            : 0.0;

        // Persist connection (void: throws on failure). The refresh token and
        // expiry travel with the access token so a later stored-token API call
        // (the share-X quest check) can refresh once the ~2h access token expires.
        // The guarded step is the only one that also marks the connection as
        // a sign-in (see OAuthIdentity::bindLink()). The sign-in name of X is
        // `twitter`.
        $newlyASignIn = (new OAuthIdentity())->bindLink(
            $userId,
            'twitter',
            (string) $xData['id'],
            function () use ($userId, $xData, $parked): void {
                $this->repository->saveConnection(
                    $userId,
                    $xData,
                    $parked['access_token'],
                    $parked['refresh_token'],
                    $parked['expires_in']
                );
            }
        );
        // Members are told when a sign-in method is added, last, so a slow
        // mail server holds up nothing before it. `finally` so an error in the
        // score steps below cannot leave a sign-in method added unannounced.
        try {
            // Calculate and store trust scores
            $trustBoost     = $this->scoreService->calculateTrustBoost($xData);
            $fraudReduction = $this->scoreService->calculateFraudReduction($xData, $trustBoost);
            $this->repository->applyTrustBoost($userId, $trustBoost, $fraudReduction);

            // Idempotent page score update: remove old impact, apply new
            $this->updatePageScores($userId, $trustBoost, $fraudReduction, $old_impact);

            // Invalidate cached X data
            delete_transient('bcc_trust_x_' . $userId);

            AuditLogger::log('x_verified', $userId, [
                'username'        => $xData['username'],
                'trust_boost'     => $trustBoost,
                'fraud_reduction' => $fraudReduction,
            ], 'user');

            // Signal quest completion for X verification.
            do_action('bcc_trust_quest_signal', $userId, 'verify_x');

            // Notify read-model sync that owner data changed.
            do_action('bcc_trust_verification_changed', $userId);

            return [
                'username'        => $xData['username'],
                'email'           => $xData['email'] ?? null,
                'trust_boost'     => $trustBoost,
                'fraud_reduction' => $fraudReduction,
                'user_id'         => $userId,
            ];
        } finally {
            try {
                if ($newlyASignIn) {
                    AccountSecurityMailer::signInMethodAdded($userId, 'twitter', true);
                } else {
                    // A repeat of a sign-in the member already held sends nothing; say so in the log.
                    AccountSecurityMailer::noticeOutcome($userId, 'twitter', 'skipped', AccountSecurityMailer::NOTICE_ALREADY_HELD);
                }
            } catch (\Throwable $e) {
                // counted by the mailer when it can be; the connection stands
            }
        }
    }

    /**
     * Disconnect X for a user and remove its score impact from their pages.
     *
     * @return array<string, mixed>
     */
    public function disconnect(int $userId): array {
        if (!$userId) {
            throw new Exception('Invalid user ID');
        }

        $connection          = $this->repository->getConnection($userId);
        $username            = ($connection !== null && $connection->x_username !== null && $connection->x_username !== '')
            ? $connection->x_username
            : 'unknown';
        $old_trust_boost     = $connection !== null ? $connection->x_trust_boost     : 0.0;
        $old_fraud_reduction = $connection !== null ? $connection->x_fraud_reduction : 0;

        $this->repository->disconnect($userId);
        (new OAuthIdentity())->unbindLink($userId, 'twitter');

        // new_impact = 0, so page scores drop by the previously applied amount
        $this->updatePageScores($userId, 0, 0, $old_trust_boost - $old_fraud_reduction);

        delete_transient('bcc_trust_x_' . $userId);

        AuditLogger::log('x_disconnected', $userId, [
            'username' => $username,
        ], 'user');

        // Revoke quest completion when X is disconnected.
        do_action('bcc_trust_quest_signal_revoke', $userId, 'verify_x');
        do_action('bcc_trust_quest_signal_revoke', $userId, 'share_x');

        // Clear the share_x validation cache so reconnecting requires a fresh
        // tweet verification. Otherwise a stale meta flag would grant the
        // bonus forever after a single legitimate share.
        delete_user_meta($userId, '_bcc_quest_shared_x');

        do_action('bcc_trust_verification_changed', $userId);

        return ['username' => $username];
    }

    /**
     * Return the hydrated connection DTO for a user, or null if not connected.
     */
    public function getStatus(int $userId): ?XConnectionDTO {
        return $this->repository->getConnection($userId);
    }

    /*
    |--------------------------------------------------------------------------
    | PRIVATE HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * A real X account: a numeric account id and a username. The old
     * placeholder identity (`x_<member>` / `user_<member>`) never qualifies.
     *
     * @param array<string, mixed>|null $xData
     * @phpstan-assert-if-true array<string, mixed> $xData
     */
    private static function isRealAccount(?array $xData): bool {
        if ($xData === null) {
            return false;
        }
        $id = $xData['id'] ?? null;
        $username = $xData['username'] ?? '';
        return (is_string($id) || is_int($id))
            && preg_match('/^[1-9][0-9]*$/', (string) $id) === 1
            && is_string($username)
            && $username !== '';
    }

    /**
     * Flag all pages owned by this user for deferred score recalculation.
     *
     * Replaces the N+1 per-page UPDATE loop with a single query.
     * The bcc_trust_process_recalculations cron picks up flagged pages
     * and recalculates scores in batch every 5 minutes.
     */
    private function updatePageScores(
        int   $userId,
        float $trustBoost,
        int   $fraudReduction,
        float $old_impact = 0.0
    ): void {
        \BCC\Trust\Core\Plugin::instance()->scoreRepository()->flagOwnerPagesForRecalculation($userId);
    }
}