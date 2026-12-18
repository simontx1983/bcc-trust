<?php

namespace BCC\Trust\Onchain\Controllers;

use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\NftHoldingsRepository;
use BCC\Trust\Onchain\Repositories\NftSelectionRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\ClaimService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Wallet REST surface for the bcc/v1 namespace.
 *
 * Exposes the self-service wallet endpoints consumed by the Next.js
 * settings + claim flows (§4.24 of the API contract):
 *
 *  - GET    /wallets                       — list current user's wallets
 *  - DELETE /wallets/{id}                  — unlink (idempotent)
 *  - GET    /chains                        — enabled-chain catalog
 *
 * Wallet connections are PRIVATE ACCOUNT DATA: every surviving wallet
 * route is scoped to `get_current_user_id()`. There is deliberately no
 * route that returns another user's wallet links in any form — see
 * docs/wallet-privacy-policy.md.
 *
 * Wallet linking + signature verification for credential auth lives in
 * \BCC\Trust\Core\REST\AuthEndpoint (§4.1: /auth/nonce, /auth/wallet-link,
 * /auth/wallet-nonce, /auth/wallet-login, /auth/wallet-signup).
 *
 * @phpstan-import-type WalletWithChain from WalletRepository
 */
class WalletController
{
    /**
     * Option switch: does unlinking a wallet revoke the account's OTHER
     * Bearer sessions? Defaults OFF.
     *
     * Revocation kills every session minted before the unlink — including a
     * wallet-login session held by whoever controls that wallet, which is the
     * point (an account owner removing a wallet someone else linked). But it
     * also kills the CALLER's session unless the client stores the fresh
     * token this route returns. So: the token is ALWAYS returned (a client
     * can adopt it any time), and an operator turns revocation ON only once
     * the frontend that stores it is in production:
     *   wp option update bcc_unlink_revokes_sessions 1
     */
    public const UNLINK_REVOKES_SESSIONS_OPTION = 'bcc_unlink_revokes_sessions';

    /**
     * Boot hooks.
     */
    public static function init(): void
    {
        add_action('rest_api_init', [__CLASS__, 'register_rest_routes']);
    }

    // ── REST API Routes ──────────────────────────────────────────────────────

    public static function register_rest_routes(): void
    {
        register_rest_route('bcc/v1', '/wallets', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [__CLASS__, 'rest_list_wallets'],
            'permission_callback' => function () {
                return is_user_logged_in() && \BCC\Core\Permissions\Permissions::is_not_suspended();
            },
        ]);

        register_rest_route('bcc/v1', '/wallets/(?P<id>\d+)', [
            'methods'             => \WP_REST_Server::DELETABLE,
            'callback'            => [__CLASS__, 'rest_unlink_wallet'],
            'permission_callback' => function () {
                return is_user_logged_in() && \BCC\Core\Permissions\Permissions::is_not_suspended();
            },
            'args' => [
                'id' => [
                    'required'          => true,
                    'type'              => 'integer',
                    'minimum'           => 1,
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);

        // GET /wallets/project/{post_id} — REMOVED 2026-07-23 (privacy).
        //
        // The route read `WHERE post_id = %d LIMIT 200` with NO user
        // scoping. `\d+` matched `0`, and no write path in the codebase
        // ever sets a non-zero `post_id` (WalletAuthController passes a
        // literal 0), so EVERY row in bcc_wallet_links had post_id = 0.
        // `/wallets/project/0` therefore returned 200 arbitrary members'
        // wallet links to any logged-in user — and full `wallet_address`
        // values to any admin — through a route that read as
        // project-scoped but was not.
        //
        // It had no frontend consumer, and the 2026-06-18 hardening audit
        // already listed it for deletion under the no-unused-code policy.
        // Wallet connections are own-account-only; the surviving surface
        // is the session-scoped GET /wallets.
        // See docs/wallet-privacy-policy.md.

        register_rest_route('bcc/v1', '/chains', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [__CLASS__, 'rest_list_chains'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function rest_list_wallets(\WP_REST_Request $req): \WP_REST_Response
    {
        unset($req);
        if (!\BCC\Core\Security\Throttle::allow('list_wallets', 30, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $userId  = get_current_user_id();
        $wallets = WalletRepository::getForUser($userId);
        $items   = array_map([self::class, 'projectWalletFields'], $wallets);

        // Account-recovery posture for the settings UI: drives the
        // "set up a recovery method" banner and mirrors the unlink
        // self-lockout guard client-side. has_recovery_email = a real
        // (non-placeholder) email is set and not pending its verification
        // code (F-332); verified_wallet_count = wallets
        // usable for wallet login.
        $resp = ApiResponse::ok([
            'items'    => $items,
            'recovery' => self::recoveryPosture($userId, WalletRepository::getVerifiedCountsForUsers([$userId])[$userId] ?? 0),
        ]);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    /**
     * The `recovery` block of GET /wallets (own account only, no address in it).
     *
     * @return array{has_recovery_email: bool, verified_wallet_count: int, has_password: bool|null, email_confirmed: bool|null, available_at: string|null, available_reason: string|null}
     */
    private static function recoveryPosture(int $userId, int $verifiedWalletCount): array
    {
        return [
            'has_recovery_email'    => AccountRecoveryService::hasRecoveryEmail($userId),
            'verified_wallet_count' => $verifiedWalletCount,
            // F-253: true / false / null (unknown, older account). Picks
            // the confirmation the account forms ask for: the current
            // password, or a signature from a verified wallet.
            'has_password'          => AccountRecoveryService::hasPassword($userId),
            // true = proven; false = a real address not proven yet (waiting
            // for its code, or from before the flag); null = nothing to
            // confirm (no address, or a wallet placeholder). Drives the
            // "Confirm my email" row in settings.
            'email_confirmed'       => AccountRecoveryService::emailConfirmed($userId),
        ] + self::recoveryAvailability($userId);
    }

    /**
     * F-332: when this session can attach a first recovery email —
     * `available_at` (ISO-8601 UTC, or null) and `available_reason`
     * ('signup_wallet' | 'wallet_age' | null). See
     * AccountCredentialCheck::recoveryEmailAvailability().
     *
     * @return array{available_at: string|null, available_reason: string|null}
     */
    private static function recoveryAvailability(int $userId): array
    {
        $a = \BCC\Trust\Core\REST\AccountCredentialCheck::recoveryEmailAvailability($userId);
        return [
            'available_at'     => $a['at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', $a['at']),
            'available_reason' => $a['reason'],
        ];
    }

    /**
     * DELETE /wallets/:id — unlink a wallet owned by the current user.
     *
     * The repository's delete enforces (id, user_id) match in the WHERE
     * clause, so passing a foreign wallet_link_id is a no-op (returns
     * `removed: false`). We don't 404 in that case because it would
     * leak whether `:id` exists for someone else.
     *
     * A true removal of the caller's own wallet also returns a fresh Bearer
     * token (`token`, `expires_in`, `token_type`) — and, when the
     * UNLINK_REVOKES_SESSIONS_OPTION switch is ON, revokes every earlier one.
     * Clients must store the returned token.
     */
    public static function rest_unlink_wallet(\WP_REST_Request $req): \WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }
        if (!\BCC\Core\Security\Throttle::allow('unlink_wallet:' . $userId, 10, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $walletLinkId = (int) $req->get_param('id');
        if ($walletLinkId <= 0) {
            return ApiResponse::error('bcc_invalid_request', 'Wallet id is required.', 400);
        }

        // Capture chain context BEFORE the delete so the audit-log meta
        // remains informative even though the wallet row is gone after the
        // call returns. We do NOT 404 on a foreign id here — see comment
        // above re: leaking existence; absent rows just produce removed=false.
        $existing = WalletRepository::getById($walletLinkId);

        // Self-lockout guard: refuse to remove the user's LAST verified
        // wallet when the account has no real recovery email. A wallet-only
        // signup carries a random, never-shown password and an
        // undeliverable placeholder email, so its last verified wallet is
        // the sole way back in — deleting it locks the user out for good.
        // Only trips for the caller's own, verified wallet; foreign/absent
        // ids fall through to the idempotent no-op below, and users with a
        // real recovery email or a second verified wallet are unaffected.
        if (
            $existing !== null
            && (int) $existing->user_id === $userId
            && !empty($existing->verified_at)
            && !AccountRecoveryService::hasRecoveryEmail($userId)
        ) {
            $verifiedCount = WalletRepository::getVerifiedCountsForUsers([$userId])[$userId] ?? 0;
            if ($verifiedCount <= 1) {
                return ApiResponse::error(
                    'bcc_last_recovery_method',
                    'This is your only verified wallet and your account has no recovery email. Add a recovery email or link another wallet before removing this one.',
                    409
                );
            }
        }

        // Only the caller's own wallet is removed. A foreign or absent id, or
        // a row that could not be read, deletes nothing: the delete would
        // match no row for the first two, and for the last there is no
        // wallet to revoke claims for, so removing the link would leave its
        // claims behind. Each answers removed=false.
        $own = $existing !== null && (int) $existing->user_id === $userId;

        // Revoke what the wallet granted BEFORE the link goes. A failure
        // refuses the unlink: the wallet stays and the member can retry, so
        // a claim never outlives the wallet that justified it.
        if ($own) {
            $refused = self::revokeClaimsBeforeUnlink($userId, $existing);
            if ($refused !== null) {
                return $refused;
            }
        }

        $removed    = $own && WalletRepository::delete($walletLinkId, $userId);
        $freshToken = null;

        // Audit only on a true state transition (own-wallet deletion) — a
        // double-tap unlink against an already-gone row yields removed=false
        // and gets no log line, mirroring the unblock pattern.
        if ($removed && $existing !== null) {
            $chainSlug     = (string) ($existing->chain_slug ?? '');
            $walletAddress = (string) ($existing->wallet_address ?? '');

            // Per-wallet on-chain data is keyed by wallet_link_id, which is
            // gone after this request. Clear it now, while we still hold the
            // id, so the disconnected wallet's NFTs stop showing in the
            // gallery/profile and a later re-link starts clean. The
            // bcc_wallet_disconnected listeners below can't do this — they
            // only receive (userId, chainSlug, walletAddress).
            NftHoldingsRepository::deleteForWalletLink($walletLinkId);
            NftSelectionRepository::deleteForWalletLink($walletLinkId, $userId);

            AuditLogger::log('wallet_unlinked', $walletLinkId, [
                'chain' => $chainSlug,
                'via'   => 'rest',
            ], 'wallet', $userId);

            // Side-channel security notification — narrows the auth
            // surface but still worth telling the user so an attacker
            // who removes their wallet (e.g. to block account recovery)
            // can't do it silently. Best-effort; never throws.
            AccountSecurityMailer::walletUnlinked($userId, $chainSlug, $walletAddress);

            // Fire the canonical disconnect event so the trust-signal
            // teardown, claim revocation + score recalc, and Helius
            // unsubscribe listeners run. This REST path deletes the row
            // directly (it does not route through
            // WalletIdentityService::unlinkWallet), so without this the
            // event — and every listener registered on it — never fires
            // and the user keeps stale trust/claims from a wallet they no
            // longer control. Listeners key on (userId, chainSlug,
            // walletAddress); the wallet_links row being already gone is
            // the expected, documented state for them. The claims were
            // already revoked above, so the claim listener's own revoke
            // finds none; it still purges the rows and recomputes.
            do_action('bcc_wallet_disconnected', $userId, $chainSlug, $walletAddress);

            // Sessions: with the switch ON, revoke every Bearer token minted
            // before this unlink — so a wallet-login session for the removed
            // wallet dies with the link (a NEW wallet-login cannot reach this
            // account either: findUserIdByAddress no longer finds the row).
            // Revoke FIRST, then mint: the fresh token carries the bumped
            // version and is the caller's working session. The token is
            // returned whether or not the switch is ON (see the constant).
            // The fresh token CONTINUES this session (F-253): an unlink is
            // not a sign-in, so it must not move auth_time forward (else a
            // wallet linked mid-session would count as linked before it).
            // Read before the revoke invalidates the presented token.
            $sessionStart = JwtToken::presentedSessionStartedAt($userId);
            if ((bool) get_option(self::UNLINK_REVOKES_SESSIONS_OPTION, false)) {
                JwtToken::revokeAllForUser($userId);
            }
            $freshToken = JwtToken::encodeContinuation(
                $userId,
                (string) get_user_meta($userId, HandleService::META_HANDLE, true),
                $sessionStart
            );
        }

        // Idempotent: removed=false on a foreign or already-deleted id
        // lets a double-tap unlink succeed without confusing the UI. Only a
        // true removal of the caller's own wallet carries a fresh token.
        $payload = [
            'ok'      => true,
            'id'      => $walletLinkId,
            'removed' => $removed,
        ];
        if ($freshToken !== null) {
            $payload['token']      = $freshToken;
            $payload['expires_in'] = JwtToken::TTL_SECONDS;
            $payload['token_type'] = 'Bearer';
        }
        $resp = ApiResponse::ok($payload);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    /**
     * Revoke every verified claim the wallet holds, before its link is
     * deleted. Each revoke goes through the audited path
     * (ClaimService::revokeAllForUser, reason `wallet_unlinked`), which frees
     * the page it granted.
     *
     * Returns null when the unlink may go ahead, or the 503 refusal when a
     * revoke failed: the link is then kept, and claims revoked before the
     * failure stay revoked. That direction is safe (a member can re-claim).
     * The opposite, a claim left on a wallet that is gone, is what this
     * prevents. It cannot share one transaction with the delete:
     * revokeAllForUser must not run inside TransactionManager::run().
     *
     * @param WalletWithChain $wallet
     */
    private static function revokeClaimsBeforeUnlink(int $userId, object $wallet): ?\WP_REST_Response
    {
        $walletAddress = (string) ($wallet->wallet_address ?? '');
        // A blank address is no wallet: matching on it would reach claims
        // that store no wallet (same guard as BonusService::handleWalletDisconnect).
        if (trim($walletAddress) === '') {
            return null;
        }
        $chainId = (int) ($wallet->chain_id ?? 0);

        try {
            [$actorKind, $actorId] = ClaimService::initiatorFor($userId, get_current_user_id());
            ClaimService::revokeAllForUser(
                $userId,
                'wallet_unlinked',
                $walletAddress,
                $chainId > 0 ? $chainId : null,
                $actorKind,
                $actorId
            );
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-onchain] wallet unlink refused: its claims could not be revoked first', [
                'user_id'        => $userId,
                'wallet_link_id' => (int) $wallet->id,
                'error'          => $e->getMessage(),
            ]);
            $refusal = ApiResponse::error(
                'bcc_unavailable',
                'This wallet could not be removed just now. Nothing was changed. Please try again in a moment.',
                503
            );
            $refusal->header('Cache-Control', 'no-store');
            return $refusal;
        }

        return null;
    }

    /**
     * Strip internal IDs (user_id, chain_id, post_id) from wallet REST responses.
     *
     * @param WalletWithChain $w
     * @return array<string, mixed>
     */
    private static function projectWalletFields(object $w): array
    {
        return [
            'id'            => (int) $w->id,
            'wallet_address'=> $w->wallet_address ?? '',
            'chain_slug'    => $w->chain_slug ?? '',
            'chain_name'    => $w->chain_name ?? '',
            'chain_type'    => $w->chain_type ?? '',
            'explorer_url'  => $w->explorer_url ?? '',
            'wallet_type'   => $w->wallet_type ?? '',
            'label'         => $w->label ?? '',
            'is_primary'    => (bool) ($w->is_primary ?? false),
            'verified'      => !empty($w->verified_at),
            'created_at'    => $w->created_at ?? null,
        ];
    }

    public static function rest_list_chains(\WP_REST_Request $req): \WP_REST_Response
    {
        if (!\BCC\Core\Security\Throttle::allow('list_chains', 30, 60)) {
            // Canonical error shape (contract §4 GET /chains: bcc_rate_limited 429).
            // A bare { message } body has no `code`, so Envelope used to wrap it
            // as a SUCCESS envelope carrying HTTP 429.
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $chains = ChainRepository::getActive();
        $safe = array_map(function (object $chain): array {
            return [
                'id'            => (int) $chain->id,
                'slug'          => $chain->slug,
                'name'          => $chain->name,
                'chain_type'    => $chain->chain_type,
                'chain_id_hex'  => $chain->chain_id_hex ?? null,
                'explorer_url'  => $chain->explorer_url ?? null,
                'native_token'  => $chain->native_token ?? null,
                // Sibling-host Media Library icon → this site (LocalUploadUrl).
                'icon_url'      => \BCC\Trust\Onchain\Support\LocalUploadUrl::rebase($chain->icon_url ?? null),
            ];
        }, $chains);
        return rest_ensure_response($safe);
    }

}
