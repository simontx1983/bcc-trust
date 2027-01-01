<?php
/**
 * RankStateService — the single read facade every rank-displaying
 * surface consumes after the Phase 5 cutover.
 *
 * Replaces RankService/FeatureAccessService-level reads everywhere:
 * `member_state` distinguishes the New Member account state (missing
 * rank_state row) from ranked members (C8 — the frontend renders a
 * distinct NewMemberChip, and an API failure is never mistaken for
 * "new member" because this field is always explicitly present in
 * data). Labels come from RankCatalog — the one slug→label home.
 *
 * List surfaces MUST use memberStatesFor (one bounded query via
 * RankStateRepository::getRanksForUsers) — the MemberSummaryPrefetcher
 * seam; per-row reads regress lists to N+1.
 *
 * @package BCC\Trust\Rank\Services
 * @since Rank redesign Phase 5 (2026-07-31)
 */

declare(strict_types=1);

namespace BCC\Trust\Rank\Services;

use BCC\Trust\Core\Support\RankCatalog;
use BCC\Trust\Rank\Repositories\FindingsRepository;
use BCC\Trust\Rank\Repositories\RankStateRepository;

if (!defined('ABSPATH')) {
    exit;
}

class RankStateService
{
    /**
     * §14.2 privileges paused during recovery grace (Phase 8): the
     * §31.4 vote-multiplier pause plus the three Phase 7 inRecovery
     * gates (ranked-Hall posting, community custody, mentor listing).
     * Slugs are wire identifiers — the frontend renders labels.
     */
    private const RECOVERY_PAUSED_PRIVILEGES = [
        'vote_multiplier',
        'ranked_hall_posting',
        'community_custody',
        'mentor_listing',
    ];

    /** Reversed findings stay visible own-view for this many days (§15.5). */
    private const REVERSED_VISIBLE_DAYS = 30;

    public function __construct(
        private readonly RankStateRepository $rankState,
        private readonly RankPromotionEngine $engine,
        private readonly ApprenticeReadinessService $readiness,
        private readonly \BCC\Trust\Rank\Support\RankScoringConfig $config,
        private readonly FindingsRepository $findings
    ) {
    }

    /**
     * §D-3 status-chip label for the pre-Apprentice New Member state.
     * New Member is a status chip, NOT a rung — `rank` stays null, but the
     * chip renders this label so the rank-chip is never empty (the Neutral
     * tier rides alongside). Gates read the rank_state row, never this label.
     */
    private const NEW_MEMBER_LABEL = 'New Member';

    /**
     * @return array{member_state: string, rank: string|null, rank_label: string|null}
     */
    public function memberState(int $userId): array
    {
        $row = $userId > 0 ? $this->rankState->getForUser($userId) : null;

        return $this->shape($row !== null ? (string) $row->rank_slug : null);
    }

    /**
     * memberState(), but a FAILED read throws instead of answering
     * "New Member".
     *
     * @return array{member_state: string, rank: string|null, rank_label: string|null}
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public function memberStateOrFail(int $userId): array
    {
        $row = $userId > 0 ? $this->rankState->getForUserOrFail($userId) : null;

        return $this->shape($row !== null ? (string) $row->rank_slug : null);
    }

    /**
     * Batched form for list surfaces (prefetcher seam).
     *
     * @param list<int> $userIds
     * @return array<int, array{member_state: string, rank: string|null, rank_label: string|null}>
     */
    public function memberStatesFor(array $userIds): array
    {
        $ranks = $this->rankState->getRanksForUsers($userIds);

        $out = [];
        foreach ($userIds as $id) {
            $iid = (int) $id;
            if ($iid > 0) {
                $out[$iid] = $this->shape($ranks[$iid] ?? null);
            }
        }
        return $out;
    }

    /**
     * The §2.5 own-profile `progression` block — canonical, backend-built
     * (the frontend derives NO thresholds, labels, or permissions from
     * this; it renders). §22.2's do-not-expose list is honored by
     * construction: no per-action point formulas, no fraud/cluster
     * signals, no other member's data.
     *
     * @return array<string, mixed>
     */
    public function progressionFor(int $userId): array
    {
        $assessment = $this->engine->assess($userId);

        if ($assessment === null) {
            // New Member — readiness view (§5.1) instead of rank math.
            return [
                'member_state' => 'new_member',
                'rank'         => null,
                'rank_label'   => self::NEW_MEMBER_LABEL,
                'readiness'    => $this->readiness->readinessFor($userId),
            ];
        }

        $row     = $assessment['row'];
        $current = (string) $row->rank_slug;
        $next    = RankCatalog::getNextRank($current);

        $categories = [];
        foreach ($this->config->categoryMax as $category => $max) {
            $categories[$category] = [
                'score' => round((float) ($assessment['categories'][$category] ?? 0.0), 2),
                'max'   => $max,
            ];
        }

        // §16.3 vesting from the tenure epoch — the member's signup date
        // (wp_users.user_registered), matching VoteWeightCalculator so the
        // displayed vesting can never drift from the applied vote weight.
        // Missing/unparseable epoch ⇒ floor (same fail-safe as the calculator).
        $user         = get_userdata($userId);
        $tenureTs     = $user !== false ? strtotime((string) $user->user_registered . ' UTC') : false;
        $elapsed      = $tenureTs !== false
            ? max(0, min($this->config->maturitySpanDays, (int) floor((time() - $tenureTs) / 86400)))
            : 0;
        $maturity = $this->config->maturityFloor
            + ($elapsed / $this->config->maturitySpanDays) * (1.0 - $this->config->maturityFloor);

        $findings = $this->findingsBlock($userId);

        return [
            'member_state'       => 'ranked',
            'rank'               => $current,
            'rank_label'         => RankCatalog::getLabel($current),
            'next_rank'          => $next,
            'next_rank_label'    => $next !== null ? RankCatalog::getLabel($next) : null,
            'rank_score'         => round($assessment['total'], 2),
            'next_threshold'     => $next !== null ? ($this->config->thresholds[$next] ?? null) : null,
            'categories'         => $categories,
            'diversity'          => [
                'contribution_types' => $assessment['contribution_types'],
                'journeyman_required' => $this->config->diversityMinimums['journeyman_categories'],
                'veteran_required'    => $this->config->diversityMinimums['veteran_categories'],
            ],
            'recognizers'        => [
                'independent'         => $assessment['recognizers'],
                'journeyman_required' => $this->config->recognizerMinimums['journeyman'],
                'veteran_required'    => $this->config->recognizerMinimums['veteran'],
            ],
            'outcomes'           => [
                'count'                  => $assessment['outcomes'],
                'types'                  => $assessment['outcome_types'],
                'veteran_required'       => $this->config->outcomeMinimums['veteran_outcomes'],
                'veteran_types_required' => $this->config->outcomeMinimums['veteran_outcome_types'],
            ],
            'trust_windows'      => $assessment['windows'],
            'vesting'            => [
                'maturity'     => round($maturity, 4),
                'days_elapsed' => $elapsed,
                'span_days'    => $this->config->maturitySpanDays,
            ],
            'decay'              => [
                'active' => $assessment['decay'] > 0.0,
                'points' => $assessment['decay'],
            ],
            'recovery'           => (string) $row->recovery_status === 'grace'
                ? [
                    // §14.2 (Phase 8): own-view recovery detail — the
                    // deadline, WHAT is paused, and one plain sentence.
                    // Never a schedule nudge (§2.7); never public (§22.3).
                    'deadline'          => (string) $row->recovery_deadline,
                    'paused_privileges' => self::RECOVERY_PAUSED_PRIVILEGES,
                    'instructions'      => 'Restore the requirements shown below before the deadline to keep your rank.',
                ]
                : null,
            // F-539: `findings_unavailable` says whether `findings` could be
            // loaded at all; when true the list is empty and is NOT "none".
            'findings'           => $findings['items'],
            'findings_unavailable' => $findings['unavailable'],
            'quests'             => $this->questsBlock($userId),
        ];
    }

    /**
     * §15 own-view findings block (Phase 8): active findings plus
     * reversals from the last 30 days. OWN VIEW ONLY — §22.3 keeps
     * everything recovery/finding-related off public surfaces; this
     * method is reached solely through progressionFor (self-scoped: own profile only). Empty list when clean.
     *
     * F-539: a list that could not be loaded is never shown as "no
     * findings". When either read fails (both throw on failure, logged by
     * the repository), `unavailable` is true and `items` is empty: the
     * member is told their findings could not be loaded, never that they
     * have none. All or nothing, so a partial list can never leave out an
     * active ceiling. The progression itself still renders: this block only
     * displays the member's own findings and writes nothing.
     *
     * @return array{items: list<array<string, mixed>>, unavailable: bool}
     */
    private function findingsBlock(int $userId): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - (self::REVERSED_VISIBLE_DAYS * 86400));
        try {
            $rows = $this->findings->getActiveForUser($userId);
            foreach ($this->findings->getRecentlyReversedForUser($userId, $since) as $reversed) {
                $rows[] = $reversed;
            }
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure) {
            return ['items' => [], 'unavailable' => true];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'                 => (int) $row->id,
                'type'               => (string) $row->finding_type,
                'severity'           => (string) $row->severity,
                'score_penalty'      => round((float) $row->score_penalty, 2),
                'ceiling_rank'       => $row->ceiling_rank_slug !== null ? (string) $row->ceiling_rank_slug : null,
                'ceiling_expires_at' => $row->ceiling_expires_at !== null ? (string) $row->ceiling_expires_at : null,
                'penalty_expires_at' => (string) $row->penalty_expires_at,
                'appeal_status'      => (string) $row->appeal_status,
                'status'             => (string) $row->status,
                'created_at'         => (string) $row->created_at,
            ];
        }
        return ['items' => $out, 'unavailable' => false];
    }

    /**
     * D-1: quests stay as onboarding guidance / achievements — the
     * POWER fields the legacy block carried (per-item weight_bonus,
     * the vote-weight multiplier) are stripped; quests grant no Rank,
     * Trust, or voting power.
     *
     * @return array{completed_count: int, total_count: int, pct: int, items: list<array{slug: string, label: string, hint: string, done: bool, category: string}>}
     */
    private function questsBlock(int $userId): array
    {
        $quests = \BCC\Trust\Core\Plugin::instance()->questProgressService();

        // Backfill quests completed before their emitter was wired
        // (throttled internally; own-view only — progression is self-only).
        $quests->reconcile($userId);
        $progress = $quests->getProgress($userId);

        $items = [];
        foreach ($progress['quests'] as $slug => $quest) {
            $items[] = [
                'slug'     => (string) $slug,
                'label'    => (string) $quest['label'],
                'hint'     => (string) $quest['hint'],
                'done'     => (bool) $quest['done'],
                'category' => (string) $quest['category'],
            ];
        }

        return [
            'completed_count' => (int) $progress['completed_count'],
            'total_count'     => (int) $progress['total_count'],
            'pct'             => (int) $progress['pct'],
            'items'           => $items,
        ];
    }

    /**
     * The §2.6 CapabilitiesBlock (replaces the retired feature_access
     * block at the Phase 5 cutover) — general write-action capability
     * per key for the profile owner. Target-specific conditions
     * (self-target, slot limits, fraud) still apply at action time;
     * this block answers "is this member CLASS of action available",
     * which is what the FE renders. Final policy: Apprentice+ AND
     * Neutral+ for all three; Journeyman never required.
     *
     * @return array<string, array{allowed: bool, reason: string|null}>
     */
    public function capabilitiesBlock(int $userId): array
    {
        $ranked  = $userId > 0 && $this->rankState->getForUser($userId) !== null;
        $tierOk  = false;
        if ($ranked) {
            $tier   = \BCC\Trust\Core\Plugin::instance()->reputationRepository()->getTier($userId);
            $tierOk = $this->config->tierOrdFor($tier) >= $this->config->tierOrdFor('neutral');
        }

        $verdict = [
            'allowed' => $ranked && $tierOk,
            'reason'  => $ranked
                ? ($tierOk ? null : 'below_neutral')
                : 'new_member',
        ];

        return [
            'write_review' => $verdict,
            'vouch'        => $verdict,
            'stand_behind' => $verdict,
        ];
    }

    /**
     * @return array{member_state: string, rank: string|null, rank_label: string|null}
     */
    private function shape(?string $rankSlug): array
    {
        if ($rankSlug === null) {
            return ['member_state' => 'new_member', 'rank' => null, 'rank_label' => self::NEW_MEMBER_LABEL];
        }

        return [
            'member_state' => 'ranked',
            'rank'         => $rankSlug,
            'rank_label'   => RankCatalog::getLabel($rankSlug),
        ];
    }
}
