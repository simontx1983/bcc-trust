<?php
/**
 * GitHub Verification Service
 *
 * Orchestrates all GitHub operations: connect, disconnect, refresh, status.
 * Controllers delegate here; this class owns all domain logic.
 *
 * @package BCC\Trust\Core
 * @subpackage GitHub
 */

namespace BCC\Trust\Core\Services\github;

use Exception;
use BCC\Trust\Core\DTO\GitHubConnectionDTO;
use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Repositories\GitHubRepository;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\OAuthIdentity;
use BCC\Trust\Core\Services\OAuthLinkState;
use BCC\Trust\Core\Security\AuditLogger;

if (!defined('ABSPATH')) {
    exit;
}

class GitHubVerificationService {

    private GitHubOAuthService $oauthService;
    private GitHubApiService   $apiService;
    private GitHubScoreService $scoreService;
    private GitHubRepository   $repository;

    public function __construct() {
        $this->oauthService = new GitHubOAuthService();
        $this->apiService   = new GitHubApiService();
        $this->scoreService = new GitHubScoreService();
        $this->repository   = new GitHubRepository();
    }

    /**
     * Return the GitHub OAuth authorisation URL for the signed-in member.
     *
     * @param string|null $origin allowed frontend origin to return to (never a path)
     */
    public function getAuthUrl(?string $origin = null): string {
        $userId = get_current_user_id();
        if (!$userId) {
            throw new Exception('User must be logged in');
        }
        $state = (new OAuthLinkState())->mint('github', $userId, $origin);
        return $this->oauthService->getAuthUrl($state);
    }

    /**
     * Exchange the callback's code and read the profile, while the code is
     * fresh. Binds nothing: the result is parked until the member completes
     * the link with their bearer and the ticket (see bind()).
     *
     * @return array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>}
     * @throws OAuthLinkException NO_ACCOUNT when GitHub gives no real account id
     */
    public function exchange(string $code): array {
        if (!$code) {
            throw new Exception('Missing OAuth code');
        }

        $accessToken = $this->oauthService->getAccessToken($code);
        if (!$accessToken) {
            throw new Exception('Failed to retrieve GitHub access token');
        }

        $githubData = $this->apiService->getUserData($accessToken);
        if (empty($githubData['login']) || (int) ($githubData['id'] ?? 0) <= 0) {
            throw new OAuthLinkException(OAuthLinkException::NO_ACCOUNT);
        }

        return [
            'access_token'  => $accessToken,
            'refresh_token' => null,
            'expires_in'    => null,
            'profile'       => $githubData,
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
     * @return array<string, mixed> username, trust_boost, fraud_reduction, user_id
     */
    public function bind(int $userId, array $parked): array {
        if (!$userId) {
            throw new Exception('Invalid user ID');
        }
        if (!get_userdata($userId)) {
            throw new Exception('User not found');
        }

        $githubData  = $parked['profile'];
        $accessToken = $parked['access_token'];
        if (empty($githubData['login']) || (int) ($githubData['id'] ?? 0) <= 0) {
            throw new OAuthLinkException(OAuthLinkException::NO_ACCOUNT);
        }

        // Capture old impact BEFORE anything is overwritten
        $old_conn   = $this->repository->getConnection($userId);
        $old_impact = $old_conn !== null
            ? $old_conn->github_trust_boost - (float) $old_conn->github_fraud_reduction
            : 0.0;

        // Persist connection (void: throws on failure). This guarded step is
        // the only one that also marks the connection as a sign-in, under the
        // identity's lock and only when no other member holds it.
        $newlyASignIn = (new OAuthIdentity())->bindLink(
            $userId,
            'github',
            (string) (int) $githubData['id'],
            function () use ($userId, $githubData, $accessToken): void {
                $this->repository->saveConnection($userId, $githubData, $accessToken);
            }
        );
        // Members are told when a sign-in method is added, last, so a slow
        // mail server holds up nothing before it. `finally` so an error in the
        // score steps below cannot leave a sign-in method added unannounced.
        try {
            // Calculate and store trust scores
            $trustBoost     = $this->scoreService->calculateTrustBoost($githubData);
            $fraudReduction = $this->scoreService->calculateFraudReduction($githubData, $trustBoost);
            $this->repository->applyTrustBoost($userId, $trustBoost, $fraudReduction);

            // Idempotent page score update: remove old impact, apply new
            $this->updatePageScores($userId, $trustBoost, $fraudReduction, $old_impact);

            // Invalidate cached GitHub data so widgets reflect the new connection immediately.
            delete_transient( 'bcc_trust_github_' . $userId );

            AuditLogger::log('github_verified', $userId, [
                'username'        => $githubData['login'],
                'trust_boost'     => $trustBoost,
                'fraud_reduction' => $fraudReduction,
                'followers'       => $githubData['followers'] ?? 0,
                'repos'           => $githubData['public_repos'] ?? 0,
            ], 'user');

            // Signal quest completion: verify_github unlocks endorsements.
            do_action('bcc_trust_quest_signal', $userId, 'verify_github');

            return [
                'username'        => $githubData['login'],
                'trust_boost'     => $trustBoost,
                'fraud_reduction' => $fraudReduction,
                'user_id'         => $userId,
            ];
        } finally {
            try {
                if ($newlyASignIn) {
                    AccountSecurityMailer::signInMethodAdded($userId, 'github', true);
                } else {
                    // A repeat of a sign-in the member already held sends nothing; say so in the log.
                    AccountSecurityMailer::noticeOutcome($userId, 'github', 'skipped', AccountSecurityMailer::NOTICE_ALREADY_HELD);
                }
            } catch (\Throwable $e) {
                // counted by the mailer when it can be; the connection stands
            }
        }
    }

    /**
     * Refresh GitHub data for an already-connected user.
     *
     * @param int $userId WordPress user ID
     * @return array<string, mixed> username, trust_boost, fraud_reduction
     */
    public function refresh(int $userId): array {
        $connection = $this->repository->getConnection($userId);

        if ($connection === null || $connection->github_username === null || $connection->github_username === '') {
            throw new Exception('GitHub not connected');
        }

        $accessToken = $connection->github_access_token_decrypted;
        if ($accessToken === null || $accessToken === '') {
            throw new Exception('GitHub token missing');
        }

        // Capture old impact BEFORE overwriting
        $old_impact = $connection->github_trust_boost - (float) $connection->github_fraud_reduction;

        // Fetch fresh data, persist, recalculate
        $githubData = $this->apiService->getUserData($accessToken);
        $this->repository->saveConnection($userId, $githubData, $accessToken, true);
        if ($this->repository->getConnection($userId) === null) {
            throw new Exception('GitHub not connected');
        }

        $trustBoost     = $this->scoreService->calculateTrustBoost($githubData);
        $fraudReduction = $this->scoreService->calculateFraudReduction($githubData, $trustBoost);
        $this->repository->applyTrustBoost($userId, $trustBoost, $fraudReduction);

        $this->updatePageScores($userId, $trustBoost, $fraudReduction, $old_impact);

        // Invalidate cached GitHub data so widgets reflect the refreshed stats.
        delete_transient( 'bcc_trust_github_' . $userId );

        return [
            'username'        => $githubData['login'],
            'trust_boost'     => $trustBoost,
            'fraud_reduction' => $fraudReduction,
        ];
    }

    /**
     * Disconnect GitHub for a user and remove its score impact from their pages.
     *
     * @param int $userId WordPress user ID
     * @return array<string, mixed> username
     */
    public function disconnect(int $userId): array {
        if (!$userId) {
            throw new Exception('Invalid user ID');
        }

        $connection          = $this->repository->getConnection($userId);
        $username            = ($connection !== null && $connection->github_username !== null && $connection->github_username !== '')
            ? $connection->github_username
            : 'unknown';
        $old_trust_boost     = $connection !== null ? $connection->github_trust_boost     : 0.0;
        $old_fraud_reduction = $connection !== null ? $connection->github_fraud_reduction : 0;

        $this->repository->disconnect($userId);
        (new OAuthIdentity())->unbindLink($userId, 'github');

        // new_impact = 0, so page scores drop by the previously applied amount
        $this->updatePageScores($userId, 0, 0, $old_trust_boost - $old_fraud_reduction);

        // Invalidate cached GitHub data so widgets stop showing the old connection.
        delete_transient( 'bcc_trust_github_' . $userId );

        AuditLogger::log('github_disconnected', $userId, [
            'username' => $username,
        ], 'user');

        // Revoke verify_github quest — re-locks endorsements until re-verified.
        do_action('bcc_trust_quest_signal_revoke', $userId, 'verify_github');

        return ['username' => $username];
    }

    /**
     * Return the hydrated connection DTO for a user, or null if not connected.
     *
     * @param int $userId WordPress user ID
     */
    public function getStatus(int $userId): ?GitHubConnectionDTO {
        return $this->repository->getConnection($userId);
    }

    /*
    |--------------------------------------------------------------------------
    | PRIVATE HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * Flag all pages owned by this user for deferred score recalculation.
     *
     * Instead of looping through N pages with individual UPDATE queries
     * (O(N) queries), this issues a single UPDATE that sets the
     * recalculate_required flag. The bcc_trust_process_recalculations cron
     * (every 5 minutes) picks up flagged pages and recalculates scores in
     * batch, collapsing multiple change events into a single recalculation.
     *
     * At 200+ pages per user this reduces query count from N+1 to 1.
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
