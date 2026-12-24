<?php

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\PageReadModelRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Trust Attestation Layer — score synthesis (Slice E).
 *
 * Folds a subject's active vouch/stand_behind attestations into its trust
 * score by producing the absolute `attestation_bonus` value that the canonical
 * formula adds. This is the synthesis-math owner; TrustScoreService remains the
 * sole owner of the FORMULA — exactly the relationship ContributionScoreService
 * has with contribution_bonus.
 *
 * Per-row weight is the immutable cast-time `weight_at_time` (already baking in
 * wallet-age × reciprocity × cohort-overlap — NOT re-applied here, that would
 * double-penalise). Synthesis applies, in order: time decay (DecayResolver, the
 * locked curve) → the §J.4 40% Elite-tier source cap → the 1.3× signal-source
 * diversity multiplier → the new-entity velocity cap (entity cards only) → the
 * hard ceiling. Every tuning value is filterable (see includes/config/attestation.php).
 *
 * @package BCC\Trust\Core\Services
 * @since Slice E (2026-06-26)
 */
final class AttestationScoreSynthesis
{
    public function __construct(
        private readonly AttestationRepository $attestationRepo,
        private readonly ReputationRepository $reputationRepo,
        private readonly ScoreRepository $scoreRepo,
        private readonly MemberSelfPageService $selfPageService
    ) {
    }

    /**
     * Recompute and persist one target's attestation_bonus, then invalidate the
     * page-score cache + enqueue the read-model re-sync. The score-row page is
     * resolved through the locked target_id invariant: a `user_profile` target
     * carries a RAW user id whose score row is its self-page (selfPageId), and
     * the row is ensured first so the bonus UPDATE has somewhere to land; every
     * `*_card` kind carries the peepso-page id directly.
     */
    public function recomputeFor(string $targetKind, int $targetId): void
    {
        if (!in_array($targetKind, AttestationRepository::TARGET_KINDS, true) || $targetId <= 0) {
            return;
        }

        if (in_array($targetKind, AttestationRepository::PAGE_TARGET_KINDS, true)) {
            $pageId = $targetId;            // *_card target_id IS the score-row page id
        } else {
            // user_profile (the only non-page kind): target_id is a raw user id.
            $pageId = $this->selfPageService->ensureSelfPage($targetId);
        }
        if ($pageId <= 0) {
            return;
        }

        $bonus = $this->synthesize($targetKind, $targetId);
        $this->scoreRepo->applyAttestationBonus($pageId, $bonus);

        // endorsement_count display denorm — refreshed here so the count is
        // LIVE on every cast/revoke/reaffirm (this method runs on all three
        // events plus the nightly decay sweep). Source of truth since the
        // legacy endorsements-table retirement: active kind=vouch
        // attestations on this exact target. VoteService::recalculateFromVotes
        // rewrites the same value on full vote recalcs; both paths converge
        // on countActiveVouchesForTarget.
        $this->scoreRepo->updateEndorsementCount(
            $pageId,
            $this->attestationRepo->countActiveVouchesForTarget([$targetKind], $targetId)
        );

        // No invalidateCache() here: both writers above bump the score-cache
        // generation themselves (F-87), including when the second one throws.
        PageReadModelRepository::enqueueDirty($pageId);
    }

    /** wp_option holding the decay sweep's resume cursor ("kind|id"). */
    public const DECAY_CURSOR_OPTION = 'bcc_trust_attestation_decay_cursor';

    /** Advisory-lock name: one decay sweep at a time, server-wide. */
    public const DECAY_LOCK = 'bcc_trust_attestation_decay';

    /**
     * The daily decay recompute (Slice E): re-synthesize every target that
     * holds an active attestation, since decay moves a score with no new
     * events.
     *
     * F-93 — two fixes over the inline loop this replaces:
     *   1. KEYSET paging (listTargetsWithActiveAttestationsAfter). OFFSET
     *      paging assumed a stable work-list, but casts and revokes during
     *      the run shift every later window, skipping or repeating targets.
     *   2. A non-blocking advisory lock, so an overlapping wp-cron run skips
     *      instead of sweeping the same targets in parallel.
     *
     * Bounded: at most $maxBatches × $batch targets per run. A run that hits
     * the bound persists its cursor and the next run resumes after it (the
     * StewardshipSweepService wrap-around model); a run that reaches the end
     * clears the cursor so the next starts from the beginning. A failed read
     * stops the run and saves the cursor at the last target processed, so it
     * is never mistaken for the end of the list.
     *
     * @param (callable(string, int): void)|null $recompute test seam; defaults to recomputeFor()
     * @return array{status: string, processed: int, failed: int, reached_end: bool}
     */
    public function runDecaySweep(?callable $recompute = null, int $batch = 500, int $maxBatches = 200): array
    {
        $recompute ??= function (string $kind, int $id): void {
            $this->recomputeFor($kind, $id);
        };

        $summary = ['status' => 'locked', 'processed' => 0, 'failed' => 0, 'reached_end' => false];

        if (!class_exists('\\BCC\\Core\\DB\\AdvisoryLock')
            || !\BCC\Core\DB\AdvisoryLock::acquire(self::DECAY_LOCK, 0)
        ) {
            return $summary;
        }

        try {
            [$afterKind, $afterId] = self::readDecayCursor();
            $summary['status'] = 'ok';

            for ($i = 0; $i < $maxBatches; $i++) {
                $targets = $this->attestationRepo->listTargetsWithActiveAttestationsAfter($afterKind, $afterId, $batch);
                if ($targets === null) {
                    $summary['status'] = 'read_failed';
                    break;
                }

                foreach ($targets as $t) {
                    try {
                        $recompute($t->target_kind, (int) $t->target_id);
                        $summary['processed']++;
                    } catch (\Throwable $e) {
                        $summary['failed']++;
                        \BCC\Core\Observability\DegradationMetrics::record('attestation_synthesis', 'decay_recompute_failed');
                    }
                    $afterKind = $t->target_kind;
                    $afterId   = (int) $t->target_id;
                }

                if (count($targets) < $batch) {
                    $summary['reached_end'] = true;
                    break;
                }
            }

            if ($summary['reached_end']) {
                delete_option(self::DECAY_CURSOR_OPTION);
            } elseif ($afterKind !== '') {
                update_option(self::DECAY_CURSOR_OPTION, $afterKind . '|' . $afterId, false);
            }
        } finally {
            \BCC\Core\DB\AdvisoryLock::release(self::DECAY_LOCK);
        }

        return $summary;
    }

    /** @return array{0: string, 1: int} */
    private static function readDecayCursor(): array
    {
        $raw = (string) get_option(self::DECAY_CURSOR_OPTION, '');
        $sep = strrpos($raw, '|');
        if ($sep === false) {
            return ['', 0];
        }
        $kind = substr($raw, 0, $sep);
        $id   = (int) substr($raw, $sep + 1);

        return in_array($kind, AttestationRepository::TARGET_KINDS, true) && $id > 0 ? [$kind, $id] : ['', 0];
    }

    /**
     * The bounded attestation_bonus for one target (read-time synthesis). Pure
     * of side effects; resolves the live tuning + elite-attestor set + entity
     * card age, then delegates the arithmetic to {@see computeBonus}.
     *
     * F-469: throws when the attestors' tiers could not be read, so
     * recomputeFor() writes nothing. Both of its callers record the failure
     * as an `attestation_synthesis` metric, and the daily decay sweep
     * re-synthesizes every target.
     *
     * @throws \RuntimeException when the attestor tiers could not be read
     */
    public function synthesize(string $targetKind, int $targetId, ?\DateTimeInterface $now = null): float
    {
        $rows = $this->attestationRepo->listActiveForSynthesis($targetKind, $targetId);
        if ($rows === []) {
            return 0.0;
        }

        $now = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $eliteIds = $this->eliteGivers($rows);
        if ($eliteIds === null) {
            throw new \RuntimeException('attestor tiers could not be read');
        }

        // Velocity cap — ENTITY CARDS ONLY, within the first window-days of the
        // card's existence. Never applies to member self-pages.
        $velocityCap = null;
        if (in_array($targetKind, AttestationRepository::PAGE_TARGET_KINDS, true)) {
            $windowDays = (int) apply_filters('bcc_attest_new_entity_window_days', BCC_ATTEST_NEW_ENTITY_WINDOW_DAYS);
            $ageDays    = self::entityCardAgeDays($targetId, $now);
            if ($ageDays !== null && $ageDays <= $windowDays) {
                $velocityCap = (float) apply_filters('bcc_attest_new_entity_velocity_cap', BCC_ATTEST_NEW_ENTITY_VELOCITY_CAP);
            }
        }

        return self::tunedBonus($rows, $eliteIds, $now, $velocityCap);
    }

    /**
     * What members' vouches would give without those from givers who joined
     * less than $minDays days ago. For {@see VotingPoints} only: nothing is
     * stored, and the bonus in the score stays as it is.
     *
     * @param list<int> $memberIds
     * @return array<int, float> by member id, ONLY for members with such a giver
     * @throws RepositoryReadFailure
     */
    public function bonusesWithoutNewGivers(array $memberIds, int $minDays, ?\DateTimeImmutable $now = null): array
    {
        $now    = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $byUser = $this->attestationRepo->listActiveWithoutNewGivers(
            $memberIds,
            gmdate('Y-m-d H:i:s', $now->getTimestamp() - $minDays * 86400)
        );

        $eliteIds = $this->eliteGivers(array_merge(...array_values($byUser)));
        if ($eliteIds === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'attestor tiers could not be read');
        }

        return array_map(
            static fn (array $rows): float => self::tunedBonus($rows, $eliteIds, $now, null),
            $byUser
        );
    }

    /**
     * Elite-tier givers among the rows, for the §J.4 elite-source cap. One read.
     *
     * @param list<object{attestor_user_id: int, weight_at_time: float, created_at: string, reaffirmed_at: ?string}> $rows
     * @return list<int>|null null when the tiers could not be read
     */
    private function eliteGivers(array $rows): ?array
    {
        if ($rows === []) {
            return [];
        }
        $tiers = $this->reputationRepo->getTiersForUsersOrUnknown(
            array_values(array_unique(array_map(static fn (object $row): int => (int) $row->attestor_user_id, $rows)))
        );

        return $tiers === null ? null : array_keys($tiers, 'elite', true);
    }

    /**
     * {@see computeBonus} with the live tuning.
     *
     * @param list<object{attestor_user_id: int, weight_at_time: float, created_at: string, reaffirmed_at: ?string}> $rows
     * @param list<int> $eliteIds
     */
    private static function tunedBonus(array $rows, array $eliteIds, \DateTimeInterface $now, ?float $velocityCap): float
    {
        return self::computeBonus(
            $rows,
            $eliteIds,
            $now,
            (float) apply_filters('bcc_attest_ceiling', BCC_ATTEST_CEILING),
            (float) apply_filters('bcc_attest_elite_source_cap_pct', BCC_ATTEST_ELITE_SOURCE_CAP_PCT),
            (float) apply_filters('bcc_attest_diversity_multiplier', BCC_ATTEST_DIVERSITY_MULTIPLIER),
            (int) apply_filters('bcc_attest_diversity_min_sources', BCC_ATTEST_DIVERSITY_MIN_SOURCES),
            $velocityCap
        );
    }

    /**
     * The pure synthesis arithmetic — no I/O, fully unit-testable with a fixed
     * clock + explicit tuning. Decay is computed via DecayResolver's static
     * factor (per-row baseline = reaffirmed_at ?? created_at). The elite-source
     * cap clamps elite-attestor weight to at most `$eliteSourceCapPct` of the
     * running total; the diversity multiplier rewards >= `$diversityMinSources`
     * distinct backers; the optional velocity cap then the ceiling bound it.
     *
     * @param list<object{attestor_user_id: int, weight_at_time: float, created_at: string, reaffirmed_at: ?string}> $rows
     * @param list<int> $eliteAttestorIds attestor ids currently at Elite tier
     */
    public static function computeBonus(
        array $rows,
        array $eliteAttestorIds,
        \DateTimeInterface $now,
        float $ceiling,
        float $eliteSourceCapPct,
        float $diversityMultiplier,
        int $diversityMinSources,
        ?float $velocityCap
    ): float {
        if ($rows === []) {
            return 0.0;
        }

        $eliteSet = [];
        foreach ($eliteAttestorIds as $id) {
            $eliteSet[(int) $id] = true;
        }

        $nowTs        = $now->getTimestamp();
        $totalDecayed = 0.0;
        $eliteDecayed = 0.0;
        $sources      = [];

        foreach ($rows as $row) {
            $weight = (float) $row->weight_at_time;
            if ($weight <= 0.0) {
                continue;
            }
            $baselineStr = ($row->reaffirmed_at !== null && $row->reaffirmed_at !== '')
                ? $row->reaffirmed_at
                : $row->created_at;
            $baselineTs = self::parseUtc($baselineStr);
            if ($baselineTs === null) {
                continue;
            }
            $ageDays = (int) max(0, intdiv($nowTs - $baselineTs, 86400));
            $dw      = $weight * DecayResolver::factorForAgeDays($ageDays);

            $totalDecayed += $dw;
            $attestor = (int) $row->attestor_user_id;
            $sources[$attestor] = true;
            if (isset($eliteSet[$attestor])) {
                $eliteDecayed += $dw;
            }
        }

        if ($totalDecayed <= 0.0) {
            return 0.0;
        }

        // §J.4 Elite-tier source cap: elite weight may contribute at most
        // `$eliteSourceCapPct` of the total — strip the over-cap excess.
        $eliteCapAbsolute = $eliteSourceCapPct * $totalDecayed;
        if ($eliteDecayed > $eliteCapAbsolute) {
            $totalDecayed -= ($eliteDecayed - $eliteCapAbsolute);
        }

        // Diversity multiplier — gated on breadth of distinct backers.
        $multiplier = (count($sources) >= $diversityMinSources) ? $diversityMultiplier : 1.0;
        $bonus      = $totalDecayed * $multiplier;

        // Velocity cap (entity cards, new-entity window) then the hard ceiling.
        if ($velocityCap !== null) {
            $bonus = min($bonus, $velocityCap);
        }
        $bonus = min($bonus, $ceiling);

        return round(max(0.0, $bonus), 2);
    }

    /**
     * Age in whole days of an entity card (peepso-page post), or null if the
     * post date can't be resolved. Used only for the entity velocity cap.
     */
    private static function entityCardAgeDays(int $postId, \DateTimeInterface $now): ?int
    {
        $dateStr = get_post_field('post_date_gmt', $postId);
        if (!is_string($dateStr)) {
            return null;
        }
        $ts = self::parseUtc($dateStr);
        if ($ts === null) {
            return null;
        }
        return (int) max(0, intdiv($now->getTimestamp() - $ts, 86400));
    }

    /** Parse a 'Y-m-d H:i:s' UTC datetime to a unix timestamp; null if invalid/zero. */
    private static function parseUtc(string $datetime): ?int
    {
        $datetime = trim($datetime);
        if ($datetime === '' || str_starts_with($datetime, '0000')) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($datetime, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
    }
}
