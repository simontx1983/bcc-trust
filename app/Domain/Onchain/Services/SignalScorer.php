<?php

namespace BCC\Trust\Onchain\Services;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Converts raw on-chain signal data into a trust score contribution.
 *
 * Score breakdown (max 20 per wallet):
 *
 *  Wallet age (max 8 pts)
 *  Transaction depth (max 7 pts)
 *  Contract deployments (max 4.8 pts)
 *
 * What counts as a transaction or a contract is decided in SignalFetcher.
 * A wallet with none that count brings 0.
 */
class SignalScorer
{
    /** @param array<string, mixed> $signals */
    public static function score(array $signals): float
    {
        return self::breakdown($signals)['total'];
    }

    /**
     * Maximum plausible values for on-chain signal data.
     *
     * These bounds catch MITM-injected or corrupted API responses.
     * Ethereum mainnet launched 2015-07-30 (~4000 days as of 2026).
     * Solana launched 2020-03-16 (~2200 days). We use generous upper
     * bounds that cover all supported chains.
     */
    private const PLAUSIBILITY_BOUNDS = [
        'wallet_age_days'    => 5000,    // ~13.7 years — no blockchain is older
        'tx_count'           => 5000000, // 5M transactions — implausible for a single wallet
        'contract_count'     => 50000,   // 50k contracts — implausible for a single deployer
    ];

    /**
     * @param array<string, mixed> $signals
     * @return array{age_days: int, tx_count: int, contract_count: int, age_score: float, depth_score: float, contract_score: float, total: float, max_possible: float|int}
     */
    public static function breakdown(array $signals): array
    {
        $age_days       = (int) ($signals['wallet_age_days'] ?? 0);
        $tx_count       = (int) ($signals['tx_count']        ?? 0);
        $contract_count = (int) ($signals['contract_count']  ?? 0);

        // Check if this chain doesn't support contract detection (e.g., Solana).
        // The flag is stored in raw_data by the fetcher. When set, contract_count
        // is excluded from scoring so chains without detection aren't penalized.
        $rawData = $signals['raw_data'] ?? [];
        if (is_string($rawData)) {
            $rawData = json_decode($rawData, true) ?: [];
        }
        $contractUnsupported = !empty($rawData['contract_count_unsupported']);

        // ── Plausibility enforcement ─────────────────────────────────
        // Clamp to reasonable maximums. Any value above these bounds
        // indicates corrupted data, API spoofing, or a bug. Log and
        // cap rather than reject — the scorer should be tolerant of
        // edge cases but not pass through impossible values.
        $anomaly = false;
        if ($age_days < 0 || $age_days > self::PLAUSIBILITY_BOUNDS['wallet_age_days']) {
            $age_days = min(max(0, $age_days), self::PLAUSIBILITY_BOUNDS['wallet_age_days']);
            $anomaly = true;
        }
        if ($tx_count < 0 || $tx_count > self::PLAUSIBILITY_BOUNDS['tx_count']) {
            $tx_count = min(max(0, $tx_count), self::PLAUSIBILITY_BOUNDS['tx_count']);
            $anomaly = true;
        }
        if ($contract_count < 0 || $contract_count > self::PLAUSIBILITY_BOUNDS['contract_count']) {
            $contract_count = min(max(0, $contract_count), self::PLAUSIBILITY_BOUNDS['contract_count']);
            $anomaly = true;
        }

        if ($anomaly) {
            \BCC\Core\Log\Logger::error('[SignalScorer] Implausible signal data clamped', [
                'original' => $signals,
                'clamped'  => compact('age_days', 'tx_count', 'contract_count'),
            ]);
        }

        $age_score      = self::ageScore($age_days);
        $depth_score    = self::depthScore($tx_count);
        // Exclude contract score for chains that don't support detection (e.g., Solana).
        $contract_score = $contractUnsupported ? 0.0 : self::contractScore($contract_count);
        $contract_max   = $contractUnsupported ? 0 : BCC_ONCHAIN_MAX_CONTRACT_SCORE;

        // The lowest steps are above 0, but an unused wallet brings nothing.
        if ($tx_count === 0) {
            $age_score = $depth_score = $contract_score = 0.0;
        }

        return [
            'age_days'          => $age_days,
            'tx_count'          => $tx_count,
            'contract_count'    => $contract_count,
            'age_score'         => $age_score,
            'depth_score'       => $depth_score,
            'contract_score'    => $contract_score,
            'total'             => min((float) BCC_ONCHAIN_MAX_TOTAL_BONUS, $age_score + $depth_score + $contract_score),
            'max_possible'      => BCC_ONCHAIN_MAX_AGE_SCORE + BCC_ONCHAIN_MAX_DEPTH_SCORE + $contract_max,
        ];
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private static function ageScore(int $days): float
    {
        return match (true) {
            $days >= (365 * 5) => 8.0,
            $days >= (365 * 3) => 6.0,
            $days >= (365 * 2) => 3.0,
            $days >= 365       => 2.0,
            $days >= 180       => 0.5,
            default            => 0.2,
        };
    }

    /**
     * Depth score tiers. Etherscan's answer holds 1,000 transactions, and received
     * or failed ones take up places in it, so an Ethereum wallet rarely reaches the
     * top tier: its count can be too low, never too high.
     */
    private static function depthScore(int $count): float
    {
        return match (true) {
            $count >= 1000 => 7.0,
            $count >= 500  => 5.0,
            $count >= 100  => 3.0,
            $count >= 20   => 1.0,
            default        => 0.2,
        };
    }

    private static function contractScore(int $count): float
    {
        $base = match (true) {
            $count >= 20 => 8.0,
            $count >= 10 => 5.0,
            $count >= 5  => 4.0,
            $count >= 3  => 3.0,
            $count >= 2  => 1.0,
            $count >= 1  => 0.5,
            default      => 0.2,
        };

        return min($base, (float) BCC_ONCHAIN_MAX_CONTRACT_SCORE);
    }
}
