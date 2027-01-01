<?php
/**
 * DecayResolver — read-time piecewise-linear decay of `weight_at_time`.
 *
 * Per Phase 1 plan §6.2 + §12 q1: applies a time-based decay factor to
 * an attestation's stored weight. The factor is the headline synthesis
 * primitive of Slice E — every reputation read, every roster ORDER BY,
 * every future reliability computation flows through this curve.
 *
 * **Curve (locked per §12 q1; the numbers stand in BCC_ATTEST_FADING,
 * includes/config/attestation.php):**
 *
 * Straight lines between the entries, flat after the last one. That flat
 * tail approximates the §12 "asymptote=0.20" intent — exposing a true
 * mathematical asymptote inside a SQL CASE would compound floating-
 * point precision risk for no observable difference vs. a flat tail.
 *
 * **Baseline (per §6.1 — reaffirm resets decay):**
 *
 * The decay age = NOW() − COALESCE(reaffirmed_at, created_at). When an
 * operator reaffirms an attestation, the baseline resets to that moment,
 * so a 2-year-old vouch that was reaffirmed yesterday decays from
 * yesterday, not the original cast. PHP callers pass the baseline
 * DateTime explicitly; SQL callers use the COALESCE expression in
 * `decayedWeightSqlExpression()`.
 *
 * **Why piecewise linear vs exponential or smooth curve:**
 *
 * - Read-time performance: a CASE WHEN piecewise expression evaluates
 *   inside MySQL's expression engine in O(constant) per row — no
 *   POW/LOG/EXP function calls. Slice E populates synthesis scores
 *   on potentially every cards-list and roster read; the cost matters.
 * - Tunability without redeployment: anchor values can be re-tuned in
 *   closed-network testing by editing the constants — no curve-shape
 *   regression because the segments stay independent.
 * - Legibility: an engineer debugging "why is this attestation
 *   weighted 0.65?" can read the curve as a table, not solve for `t`
 *   in a continuous function.
 *
 * **Where this function gets called (PR-5 only):**
 *
 *   - `AttestationRepository::listByTarget` via the SQL expression
 *     — drives the §J.4 roster ORDER BY when sort=decayed_weight
 *
 * Phase 1.6+ will add the synthesis layer consumers: reputation score
 * compositor, operator-reliability computer, divergence-state
 * classifier. Each calls `decayedWeight()` directly with PHP DateTimes
 * sourced from the cached/queried attestation rows.
 *
 * **Sibling SQL idiom:** the SQL CASE structure mirrors VoteRepository's
 * `applyTimeDecay` block at lines 828–833 (TIMESTAMPDIFF/86400.0 age,
 * CASE WHEN factor → multiply). Cross-call-site grep `TIMESTAMPDIFF.*86400`
 * surfaces both decay sites — by design.
 *
 * @package BCC\Trust\Core\Services
 * @since V2 Trust Attestation Layer PR-5 (2026-05-13)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use DateTimeInterface;

if (!defined('ABSPATH')) {
    exit;
}

final class DecayResolver
{
    /**
     * Apply the decay curve to a stored `weight_at_time` value.
     *
     * @param float             $weight    The cast-time weight from
     *                                     `bcc_trust_attestations.weight_at_time`.
     * @param DateTimeInterface $baseline  The decay-baseline timestamp.
     *                                     Use `COALESCE(reaffirmed_at, created_at)`
     *                                     on the SQL side; in PHP, pass the
     *                                     equivalent (reaffirmed_at if set,
     *                                     created_at otherwise).
     * @param DateTimeInterface $now       Current time. Tests pass a fixed
     *                                     clock; production passes `new
     *                                     DateTimeImmutable('now', UTC)`.
     */
    public function decayedWeight(
        float $weight,
        DateTimeInterface $baseline,
        DateTimeInterface $now
    ): float {
        $ageSeconds = $now->getTimestamp() - $baseline->getTimestamp();
        if ($ageSeconds <= 0) {
            return $weight * self::factorForAgeDays(0);
        }
        $ageDays = (int) floor($ageSeconds / 86400);
        return $weight * self::factorForAgeDays($ageDays);
    }

    /**
     * The piecewise factor for a given age in days. Public + static so
     * synthesis paths that already have an integer day count (e.g. a
     * batch worker iterating rows) can call without constructing a
     * service instance.
     */
    public static function factorForAgeDays(int $ageDays): float
    {
        $fromDay = 0;
        $from    = BCC_ATTEST_FADING[0];
        foreach (BCC_ATTEST_FADING as $day => $factor) {
            if ($ageDays <= $day) {
                return self::interpolate($ageDays, $fromDay, $day, $from, $factor);
            }
            [$fromDay, $from] = [$day, $factor];
        }

        return $from;
    }

    /**
     * Linear interpolation between two anchors. Pure; no side effects.
     */
    private static function interpolate(
        int $age,
        int $aStart,
        int $aEnd,
        float $fStart,
        float $fEnd
    ): float {
        $range = $aEnd - $aStart;
        if ($range <= 0) {
            return $fStart;
        }
        $progress = ($age - $aStart) / $range;
        return $fStart + ($fEnd - $fStart) * $progress;
    }

    /**
     * SQL expression equivalent to `weight_at_time * factorForAgeDays(age)`,
     * suitable for inline ORDER BY use. Returns a SAFE-to-interpolate
     * string — every value is a config constant (never user input).
     *
     * Mirrors VoteRepository's `applyTimeDecay` SQL idiom for cross-
     * call-site consistency. Caller is responsible for ensuring the
     * surrounding table-alias context exposes `weight_at_time`,
     * `reaffirmed_at`, and `created_at` columns by those names. The
     * existing `bcc_trust_attestations` schema does — direct table
     * scans require no aliasing.
     *
     * Returned shape (multi-line for legibility — collapse if needed):
     *
     *   weight_at_time * CASE
     *     WHEN <age> <= 0    THEN 1.00
     *     WHEN <age> <= 90   THEN 1.00 - ((<age> - 0) / 90) * 0.10
     *     WHEN <age> <= 365  THEN 0.90 - ((<age> - 90) / 275) * 0.20
     *     WHEN <age> <= 1095 THEN 0.70 - ((<age> - 365) / 730) * 0.30
     *     WHEN <age> <= 1825 THEN 0.40 - ((<age> - 1095) / 730) * 0.20
     *     ELSE 0.20
     *   END
     */
    public static function decayedWeightSqlExpression(): string
    {
        // Decay baseline: reaffirm wins over original cast (plan §6.1).
        // Mirrors VoteRepository.php:830 — TIMESTAMPDIFF(SECOND,…) / 86400.0
        // — so `git grep TIMESTAMPDIFF.*86400` surfaces both decay sites.
        $age = 'TIMESTAMPDIFF(SECOND, COALESCE(reaffirmed_at, created_at), UTC_TIMESTAMP()) / 86400.0';

        // Ranges are cast to float so MySQL does float division rather than
        // truncating int division.
        $when    = '';
        $fromDay = 0;
        $from    = BCC_ATTEST_FADING[0];
        foreach (BCC_ATTEST_FADING as $day => $factor) {
            $when .= $day === 0
                ? "WHEN {$age} <= {$day} THEN {$factor}"
                : "\n      WHEN {$age} <= {$day} THEN {$from} - (({$age} - {$fromDay}) / " . (float) ($day - $fromDay) . ') * ' . ($from - $factor);
            [$fromDay, $from] = [$day, $factor];
        }

        return "weight_at_time * CASE
      {$when}
      ELSE {$from}
    END";
    }
}
