<?php
/**
 * WalletAgeWeighter — wallet-age Sybil-mitigation multiplier.
 *
 * Plan §9 critical-risk-mitigation item #1: wallet-age weighting.
 * Plan §6.3 contract: `weightFor(int $attestorUserId): float` returns
 * a [0.5, 1.0] multiplier based on the attestor's oldest verified
 * wallet-link age.
 *
 * The intent (per risk-assessment §5 item 1): a Sybil farming attestation
 * pressure can cheaply spin up brand-new accounts and link a wallet today.
 * Without wallet-age weighting, those casts count exactly as much as a
 * five-year-old operator's. The multiplier doesn't reject — it dampens —
 * so legitimate new operators still participate, just with less weight
 * until they've accumulated on-chain history.
 *
 * §12 q5 — the older the wallet, the more a vouch is worth. The steps stand in
 * BCC_ATTEST_WALLET_AGE_FACTORS (includes/config/attestation.php).
 *
 * Edge cases:
 *   - User has NO verified wallet → the first factor (maximum penalty). Without
 *     a verified wallet there's no on-chain identity at all; the
 *     operator may still cast attestations (cast endpoint doesn't gate
 *     on wallet-presence today) but their weight is the floor.
 *   - User has multiple verified wallets → uses the OLDEST. A late-
 *     linked second wallet doesn't degrade the operator's standing.
 *   - Future-dated verified_at (clock skew, etc.) → treated as age 0,
 *     i.e. the first factor. Defensive against weird data.
 *
 * The multiplier is applied at cast-time, captured in
 * `bcc_trust_attestations.weight_at_time` per §J.4 ledger semantics:
 * later wallet aging doesn't retroactively reweight historical casts.
 *
 * @package BCC\Trust\Core\Services
 * @since V2 Trust Attestation Layer PR-4 (2026-05-13)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Onchain\Repositories\WalletRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class WalletAgeWeighter
{
    /**
     * Resolve the wallet-age multiplier for the given user.
     *
     * @param int $attestorUserId The operator casting an attestation.
     * @return float A multiplier in [0.5, 1.0] suitable for direct
     *               multiplication into `weight_at_time` at cast.
     */
    public function weightFor(int $attestorUserId): float
    {
        $oldest   = $attestorUserId > 0 ? WalletRepository::oldestVerifiedAt($attestorUserId) : null;
        $linkedTs = $oldest === null ? false : strtotime($oldest . ' UTC');

        // No confirmed wallet, or a date nobody can read: counts as a wallet
        // of today, so the first factor. The member can still vouch.
        $ageSeconds = $linkedTs === false ? 0 : time() - $linkedTs;

        $weight = BCC_ATTEST_WALLET_AGE_FACTORS[0];
        foreach (BCC_ATTEST_WALLET_AGE_FACTORS as $day => $factor) {
            if ($ageSeconds >= $day * 86400) {
                $weight = $factor;
            }
        }

        return $weight;
    }
}
