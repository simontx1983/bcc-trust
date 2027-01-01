<?php
/**
 * AttestationService — §J wire contract orchestrator.
 *
 * Generalized successor to EndorsementService per the §J.11
 * "endorse collapses into vouch" migration. EndorsementService
 * remains in place during Phase 1 — it owns the legacy
 * bcc_trust_endorsements row writes that current entity cards still
 * depend on. AttestationService owns the new bcc_trust_attestations
 * row reads + (in later slices) writes.
 *
 * Phase 1 scope (this slice): viewer-attestation read path only.
 * Service exposes a single method that the entity view-model
 * composers call to populate the FE's `viewer_attestation` field.
 *
 * Subsequent slices add:
 *   - Slice B: eligibility checks + permissions population
 *   - Slice C: mutation methods (vouch, standBehind, revoke, reaffirm)
 *   - Slice D: roster query + REST endpoints
 *   - Slice E: synthesis math (decay, Reputation Score, Reliability
 *     Standing classification)
 *
 * Per the constitution and Phase 1 plan §6.1, the eventual full
 * method surface is:
 *   - cast(int $attestorUserId, string $targetKind, int $targetId,
 *          string $kind, ?string $contextNote): array
 *   - revoke(int $attestorUserId, int $attestationId): array
 *   - reaffirm(int $attestorUserId, int $attestationId): array
 *   - getForTarget(string $targetKind, int $targetId,
 *                  array $options): array
 *   - getReliabilityFor(int $attestorUserId): array
 *
 * Constitutional alignment:
 *   - §J.4.1 synthesis invisibility: this service never returns
 *     numeric weights, multipliers, or decay outputs. The
 *     viewer-attestation shape carries only id + created_at per the
 *     locked §J.6 view-model.
 *   - §J.3.2 asymmetric display: never returns numeric reliability;
 *     that's the per-attestor self-mirror surface (`/me/reliability`)
 *     in a later slice.
 *
 * @package BCC\Trust\Core\Services
 * @since V2 Trust Attestation Layer (2026-05-13)
 */

namespace BCC\Trust\Core\Services;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\AttestorReliabilityCacheRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Core\Support\CacheManager;
use BCC\Trust\Core\Support\MemberTargetAccess;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class AttestationService
{
    private const STANDING_NOT_CHECKED = 'Your standing could not be checked right now. Please try again.';

    /**
     * Reputation tiers that satisfy the Dispute gate per §J.1
     * "must be ≥ trusted standing to file disputes."
     *
     * @var list<string>
     */
    private const TRUSTED_PLUS_TIERS = ['trusted', 'elite'];

    /**
     * §J.1 Backing bandwidth model — concurrent active-attestation
     * slots per attestor tier. Graduated bonus slots (§J.1 long-term
     * graph health refinements) ship in Slice E; V1 returns 0 for
     * `graduated`, so effective_total === baseline here.
     *
     * Caution + Risky = 0 means those tiers cannot cast new
     * stand_behind attestations at all (existing ones still revocable).
     * Vouch is abundant — no slot model. Surface in the §J.6 view-model
     * via `attestor_summary.stand_behind_slots_total` / `_used`.
     *
     * @var array<string, int>
     */
    private const STAND_BEHIND_BASELINE_SLOTS = [
        'elite'   => 7,
        'trusted' => 5,
        'neutral' => 3,
        'caution' => 0,
        'risky'   => 0,
    ];

    /** §J.2 contract: context_note ≤ 280 chars (Twitter-prior). */
    private const CONTEXT_NOTE_MAX_LENGTH = 280;

    /** §J.4.1 weight_at_time default for V1; synthesis hardening Slice E. */
    private const DEFAULT_WEIGHT = 1.0;

    /**
     * Per-attestor MySQL advisory-lock prefix. Serializes all cast /
     * revoke / reaffirm operations by the same attestor so concurrent
     * mutations can't (a) double-spend a stand_behind slot, (b) race
     * past an idempotency check, or (c) interleave revoke + cast for
     * the same row.
     */
    private const LOCK_PREFIX_ATTESTOR = 'bcc_attestation_a_';

    /**
     * Per-target advisory lock prefix. Serializes order_in_target
     * computation so two attestors casting on the same target can't
     * collide on attestation_order_in_target (used by the FE to
     * surface §J.1 first-mover protection).
     */
    private const LOCK_PREFIX_TARGET = 'bcc_attestation_t_';

    /** Advisory lock wait timeout (seconds). */
    private const LOCK_WAIT_SECS = 5;

    public function __construct(
        private readonly AttestationRepository $repo,
        private readonly ReputationRepository $reputationRepo,
        private readonly UserInfoRepository $userInfoRepo,
        private readonly WalletAgeWeighter $walletAgeWeighter,
        private readonly ReciprocityPenaltyResolver $reciprocityResolver,
        private readonly DormancyDetector $dormancyDetector,
        private readonly CohortOverlapDampener $cohortOverlapDampener,
        private readonly DivergenceStateClassifier $divergenceClassifier,
        private readonly ContestedStateExplainer $contestedStateExplainer,
        private readonly AttestationOutcomeClassifier $outcomeClassifier,
        private readonly AttestorReliabilityCacheRepository $reliabilityCacheRepo
    ) {
    }

    /**
     * Build the `viewer_attestation` view-model shape per
     * api-contract-v1.md §4.20 §J.6.
     *
     * Returns the locked shape:
     *   {
     *     "vouch":        { "id": int, "created_at": "ISO" } | null,
     *     "stand_behind": { "id": int, "created_at": "ISO" } | null
     *   }
     *
     * Composers call this to populate the FE's
     * `MemberProfile.viewer_attestation` / `Card.viewer_attestation`
     * field. The FE's AttestationActionCluster reads this to render
     * cast states ("VOUCHED" / "BACKING") on the action
     * buttons.
     *
     * Anon viewers (viewerUserId === 0) get null returned —
     * composers should omit the field entirely from anon responses
     * rather than emit nulls.
     *
     * @return array{
     *   vouch: array{id: int, created_at: string}|null,
     *   stand_behind: array{id: int, created_at: string}|null
     * }|null
     */
    public function getViewerAttestation(
        int $viewerUserId,
        string $targetKind,
        int $targetId
    ): ?array {
        if ($viewerUserId <= 0) {
            return null;
        }

        $rows = $this->repo->findActiveByAttestorAndTarget(
            $viewerUserId,
            $targetKind,
            $targetId
        );

        return $this->shapeViewerAttestationFromRows($rows);
    }

    /**
     * Shape a pair of raw active-attestation rows into the locked
     * §4.20 viewer_attestation wire shape. The ONE place the shaping
     * lives: getViewerAttestation routes its single-target repo read
     * through here, and the cards-list path shapes
     * PageCardPrefetcher's batched `viewer_attestations[$pageId]`
     * rows through the same method — so the two paths can never emit
     * divergent shapes.
     *
     * @param array{vouch: object|null, stand_behind: object|null} $rows
     * @return array{
     *   vouch: array{id: int, created_at: string}|null,
     *   stand_behind: array{id: int, created_at: string}|null
     * }
     */
    public function shapeViewerAttestationFromRows(array $rows): array
    {
        return [
            'vouch'        => self::shapeViewerSlot($rows['vouch']),
            'stand_behind' => self::shapeViewerSlot($rows['stand_behind']),
        ];
    }

    /**
     * Compute the four §J.6 action-permission entries the viewer
     * sees on this target. Each entry is the locked
     * `{allowed, unlock_hint}` shape compatible with both
     * MemberPermission and CardPermissionEntry surfaces.
     *
     * §N7 visibility semantics:
     *   - `allowed=true`                          → button renders enabled
     *   - `allowed=false, unlock_hint=<text>`     → button renders disabled
     *                                               with inline aspirational
     *                                               copy (path forward visible)
     *   - `allowed=false, unlock_hint=null`       → button HIDDEN (FE checks
     *                                               for this and omits the
     *                                               slot per §N7 structural-
     *                                               impossible rule)
     *
     * unlock_hint tone (per the Phase 1 plan + risk-assessment
     * emotional calibration):
     *   - Aspirational, not exclusionary
     *   - Anti-shame: no language like "you lack" or "you can't"
     *   - Anti-elitism: no tier comparisons ("Elite operators can…")
     *   - Single sentence, ends with a period
     *
     * Self-target prevention: the viewer cannot attest against their
     * own profile or against an entity they own (post_author).
     * Returns hidden — there's no aspirational path; it's structurally
     * impossible.
     *
     * Tier gates: anon → "Sign in to <verb>." Below threshold →
     * "Reach <Tier> standing to <verb>." Threshold reached → allowed.
     *
     * Vouch and Back also ask {@see self::attestorRefusal()}, the rule the
     * write asks, and give its reason before the press. Report doesn't.
     *
     * Backing in Phase 1 Slice B uses the same gate as Vouch.
     * Bandwidth slot enforcement lands in Slice C alongside mutation
     * endpoints; until then, eligible operators see plain "BACK"
     * rather than the "BACK · N OF M" allocation indicator.
     *
     * This method emits can_vouch + can_stand_behind + can_report only.
     * The sole person-level negative action is can_report; vote-disputes
     * are owner-only via can_open_dispute, resolved by the card composer
     * (PageOwnerResolver::isOwner), not here. The dead can_dispute
     * "attestation cast" gate was retired 2026-07-08.
     *
     * @return array{
     *   can_vouch: array{allowed: bool, unlock_hint: string|null},
     *   can_stand_behind: array{allowed: bool, unlock_hint: string|null},
     *   can_report: array{allowed: bool, unlock_hint: string|null}
     * }
     */
    public function getViewerActionPermissions(int $viewerUserId, int $targetOwnerUserId): array
    {
        // Per-request memo: this (viewer,target) resolution is queried up to 3×
        // while composing one /users/:handle response (resolvePermissions, the
        // profile composer's direct call, and the member-card summary path).
        // Stable within a request, so cache it (Phase 7 dedup).
        $key = $viewerUserId . ':' . $targetOwnerUserId;
        return $this->viewerActionPermsCache[$key]
            ??= $this->computeViewerActionPermissions($viewerUserId, $targetOwnerUserId);
    }

    /**
     * @var array<string, array{can_vouch: array{allowed: bool, unlock_hint: string|null}, can_stand_behind: array{allowed: bool, unlock_hint: string|null}, can_report: array{allowed: bool, unlock_hint: string|null}}>
     */
    private array $viewerActionPermsCache = [];

    /**
     * @return array{
     *   can_vouch: array{allowed: bool, unlock_hint: string|null},
     *   can_stand_behind: array{allowed: bool, unlock_hint: string|null},
     *   can_report: array{allowed: bool, unlock_hint: string|null}
     * }
     */
    private function computeViewerActionPermissions(
        int $viewerUserId,
        int $targetOwnerUserId
    ): array {
        // Anon viewer: visible-but-disabled with sign-in copy across
        // all actions. Aspirational visibility per §N7 — never hide,
        // always invite.
        if ($viewerUserId <= 0) {
            return [
                'can_vouch' => [
                    'allowed'     => false,
                    'unlock_hint' => 'Sign in to vouch for operators.',
                ],
                'can_stand_behind' => [
                    'allowed'     => false,
                    'unlock_hint' => 'Sign in to back operators.',
                ],
                'can_report' => [
                    'allowed'     => false,
                    'unlock_hint' => 'Sign in to report.',
                ],
            ];
        }

        // Self-target: structurally impossible. Hide per §N7
        // (allowed=false, unlock_hint=null → FE omits the slot).
        // The viewer cannot attest about themselves; there is no
        // aspirational path forward.
        if ($targetOwnerUserId > 0 && $viewerUserId === $targetOwnerUserId) {
            $hidden = ['allowed' => false, 'unlock_hint' => null];
            return [
                'can_vouch'        => $hidden,
                'can_stand_behind' => $hidden,
                'can_report'       => $hidden,
            ];
        }

        // Tier gate. Below Neutral standing → aspirational hint that
        // names the threshold without explaining the math (per §J.4.1
        // synthesis invisibility + §J.7 heuristic #2 "no synthesis
        // mechanics in copy").
        // F-469: a standing that could not be read allows nothing. It is
        // not presented as "below Neutral" either: the hint says so.
        $viewerTier = $this->reputationRepo->getTierOrUnknown($viewerUserId);
        if ($viewerTier === null) {
            $unknown = ['allowed' => false, 'unlock_hint' => self::STANDING_NOT_CHECKED];
            return [
                'can_vouch'        => $unknown,
                'can_stand_behind' => $unknown,
                'can_report'       => $unknown,
            ];
        }
        $isNeutralPlus = in_array($viewerTier, UserViewService::GOOD_STANDING_TIERS, true);

        // Suspended or a New Member: neither may vouch or back. First, as in
        // the write, so both name the same reason.
        $refusal = $this->viewerAttestorRefusal($viewerUserId);
        $locked  = $refusal === null ? null : [
            'allowed'     => false,
            'unlock_hint' => $refusal === false
                ? self::STANDING_NOT_CHECKED
                : $refusal,
        ];

        if (!$isNeutralPlus) {
            return [
                'can_vouch' => $locked ?? [
                    'allowed'     => false,
                    'unlock_hint' => 'Reach Neutral standing to vouch.',
                ],
                'can_stand_behind' => $locked ?? [
                    'allowed'     => false,
                    'unlock_hint' => 'Reach Neutral standing to back operators.',
                ],
                'can_report' => [
                    'allowed'     => false,
                    'unlock_hint' => 'Reach Neutral standing to report.',
                ],
            ];
        }

        // All gates pass for Phase 1 Slice B. Backing slot
        // enforcement lands in Slice C; for now, eligible operators
        // see plain BACK (the FE's allocation indicator
        // "BACK · N OF M" stays plain "BACK" when
        // the slot fields aren't yet supplied).
        $allowed = ['allowed' => true, 'unlock_hint' => null];
        return [
            'can_vouch'        => $locked ?? $allowed,
            'can_stand_behind' => $locked ?? $allowed,
            'can_report'       => $allowed,
        ];
    }

    /** @var array<int, string|null> viewer id => {@see self::attestorRefusal()}, for this request */
    private array $attestorRefusals = [];

    /**
     * {@see self::attestorRefusal()} for the permissions, read once per viewer
     * and request however many targets a list has. An answer that could not be
     * read is not kept. The write never comes through here.
     */
    private function viewerAttestorRefusal(int $viewerUserId): string|false|null
    {
        if (array_key_exists($viewerUserId, $this->attestorRefusals)) {
            return $this->attestorRefusals[$viewerUserId];
        }
        $refusal = self::attestorRefusal($viewerUserId);
        if ($refusal !== false) {
            $this->attestorRefusals[$viewerUserId] = $refusal;
        }

        return $refusal;
    }

    /**
     * Batched per-author vouch state + can-vouch permission for a list of
     * post/comment authors (the feed-byline + commenter Vouch toggle).
     *
     * One bounded IN-list query resolves the viewer's active attestations
     * across every distinct author on the page (the §4 no-N+1 guarantee);
     * `can_vouch` reuses the per-request-memoised permission resolver, whose
     * only DB reads are the VIEWER's tier and rank — resolved once and shared
     * across all authors. Self-target authors come back with `can_vouch.allowed=false`
     * (the FE omits the slot — you cannot vouch yourself).
     *
     * Anon viewers (id ≤ 0) get an EMPTY map — zero queries, and the author
     * blocks stay byte-identical to the pre-vouch shape (the byline button is
     * authed-only; the aspirational sign-in CTA lives on the profile cluster).
     *
     * @param list<int> $authorUserIds
     * @return array<int, array{
     *   viewer_attestation: array{vouch: array{id:int,created_at:string}|null, stand_behind: array{id:int,created_at:string}|null},
     *   can_vouch: array{allowed: bool, unlock_hint: string|null}
     * }>
     */
    public function getViewerVouchStateForAuthors(int $viewerUserId, array $authorUserIds): array
    {
        if ($viewerUserId <= 0) {
            return [];
        }

        $ids = [];
        foreach ($authorUserIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $distinct = array_keys($ids);

        // One batched IN-list read of the viewer's active attestations across
        // every author, pre-grouped per target into {vouch, stand_behind} rows.
        $rowsByTarget = $this->repo->findActiveByAttestorForTargets(
            $viewerUserId,
            'user_profile',
            $distinct
        );

        $out = [];
        foreach ($distinct as $authorId) {
            $grouped = $rowsByTarget[$authorId] ?? ['vouch' => null, 'stand_behind' => null];
            $out[$authorId] = [
                'viewer_attestation' => $this->shapeViewerAttestationFromRows($grouped),
                // Memoised; the viewer's tier and rank are read once and reused for all authors.
                'can_vouch'          => $this->getViewerActionPermissions($viewerUserId, $authorId)['can_vouch'],
            ];
        }

        return $out;
    }

    /**
     * Profile-scoped Dispute permission per §J.1 Phase 1.5. Returns
     * the hidden shape for Phase 1 — profile-scoped disputes ship in
     * Phase 1.5 per the constitution + Phase 1 plan. Composers can
     * still call this; the FE will hide the action via §N7 (allowed=
     * false, unlock_hint=null → no button rendered).
     *
     * When Phase 1.5 ships, this method's body changes to apply the
     * Trusted+ tier gate. The signature stays stable so composers
     * don't need to re-wire.
     *
     * @return array{allowed: bool, unlock_hint: string|null}
     */
    public function getViewerCanDisputeProfile(
        int $viewerUserId,
        int $targetUserId
    ): array {
        // Phase 1: hide. Phase 1.5 enables this with the Trusted-plus
        // gate and the existing dispute panel mechanic extended to
        // user_profile target_kind.
        return ['allowed' => false, 'unlock_hint' => null];
    }

    /**
     * Tier-comparison utility: is the viewer at Trusted+ standing?
     * A reusable tier predicate (the retired can_dispute gate formerly
     * consumed it); kept for tier-gated surfaces.
     *
     * @phpstan-impure The tier is read from the reputation repo;
     *                 functionally pure across one request, but
     *                 changes between requests as scores recompute.
     */
    public function viewerIsTrustedPlus(int $viewerUserId): bool
    {
        if ($viewerUserId <= 0) {
            return false;
        }
        // F-469: a tier that could not be read is not Trusted+.
        $tier = $this->reputationRepo->getTierOrUnknown($viewerUserId);
        return $tier !== null && in_array($tier, self::TRUSTED_PLUS_TIERS, true);
    }

    // ──────────────────────────────────────────────────────────────────
    // Mutation orchestrators — §4.20 §J.2 / §J.2.1 / §J.3
    // ──────────────────────────────────────────────────────────────────

    /**
     * Side-effect-free cast eligibility check — the pre-lock gate
     * sequence extracted verbatim from cast() (Rank Phase 3) so the
     * shadow CapabilityResolver can delegate to the SAME implementation
     * instead of growing a parallel one (§11). cast() calls this first;
     * the transactional stand_behind slot check deliberately stays
     * inside cast()'s locked region (race-correct there).
     *
     * Pure reads only: input validation, target resolution, self-target,
     * tier ≥ Neutral, fraud-clear. Throws on the first failure.
     *
     * @return int The resolved target owner user id (reused by cast()).
     * @throws AttestationException on any eligibility failure
     */
    public function checkCastEligibility(
        int $attestorUserId,
        string $targetKind,
        int $targetId,
        string $kind
    ): int {
        if ($attestorUserId <= 0) {
            throw new AttestationException(
                AttestationException::CODE_INVALID_REQUEST,
                'Attestor required.',
                400
            );
        }

        self::assertAttestorMayAttest($attestorUserId);

        if (!in_array($targetKind, AttestationRepository::TARGET_KINDS, true)) {
            throw new AttestationException(
                AttestationException::CODE_INVALID_REQUEST,
                'Invalid target_kind.',
                400
            );
        }
        if (!in_array($kind, AttestationRepository::KINDS, true)) {
            throw new AttestationException(
                AttestationException::CODE_INVALID_REQUEST,
                'Invalid attestation kind.',
                400
            );
        }
        if ($targetId <= 0) {
            throw new AttestationException(
                AttestationException::CODE_INVALID_REQUEST,
                'Invalid target_id.',
                400
            );
        }

        $targetOwnerId = self::resolveTargetOwnerUserId($targetKind, $targetId);
        if ($targetOwnerId <= 0) {
            throw new AttestationException(
                AttestationException::CODE_NOT_FOUND,
                'Target not found.',
                404
            );
        }
        self::assertTargetAttestable($attestorUserId, $targetKind, $targetId);
        self::assertNotSelfTarget($targetKind, $targetId, $attestorUserId);

        $this->assertAttestorInGoodStanding($attestorUserId, $kind);

        $this->assertFraudClear($attestorUserId);

        return $targetOwnerId;
    }

    /**
     * Cast a new attestation per `POST /bcc/v1/me/attestations` (§J.2).
     *
     * Idempotent on (attestor, target_kind, target_id, kind): an
     * existing active row is returned with `status: "existing"` rather
     * than erroring. This is what makes the action surface safe under
     * double-click / network retry — the FE can call cast() twice and
     * still see one row.
     *
     * Race-safety boundary: cast()'s critical section is wrapped in
     *   (a) a per-attestor MySQL advisory lock (serializes all this
     *       operator's mutations — prevents double-spending a
     *       stand_behind slot)
     *   (b) a per-target MySQL advisory lock (serializes
     *       attestation_order_in_target computation so two operators
     *       casting on the same target don't collide on the first-mover
     *       position)
     *   (c) TransactionManager::run with FOR UPDATE on the unique-key
     *       range (prevents the idempotency check from racing the
     *       insert)
     * Locks released after COMMIT (finally block) so waiters see the
     * committed insert under any isolation level.
     *
     * @return array<string, mixed> §J.2 response shape
     * @throws AttestationException on validation / eligibility / race
     */
    public function cast(
        int $attestorUserId,
        string $targetKind,
        int $targetId,
        string $kind,
        ?string $contextNote
    ): array {
        $targetOwnerId = $this->checkCastEligibility($attestorUserId, $targetKind, $targetId, $kind);
        $cleanNote     = self::sanitizeContextNote($contextNote);

        $attestorLockKey = self::LOCK_PREFIX_ATTESTOR . $attestorUserId;
        $targetLockKey   = self::LOCK_PREFIX_TARGET . $targetKind . '_' . $targetId;

        if (!AdvisoryLock::acquire($attestorLockKey, self::LOCK_WAIT_SECS)) {
            throw new AttestationException(
                AttestationException::CODE_RATE_LIMITED,
                'Attestation system is busy. Please try again in a moment.',
                429
            );
        }
        $targetLocked = AdvisoryLock::acquire($targetLockKey, self::LOCK_WAIT_SECS);
        if (!$targetLocked) {
            AdvisoryLock::release($attestorLockKey);
            throw new AttestationException(
                AttestationException::CODE_RATE_LIMITED,
                'Attestation system is busy. Please try again in a moment.',
                429
            );
        }

        try {
            /** @var array{row: object|null, status: string} $result */
            $result = TransactionManager::run(function () use (
                $attestorUserId, $targetKind, $targetId, $kind, $cleanNote
            ): array {
                $existing = $this->repo->findActiveOneByAttestorTargetKind(
                    $attestorUserId,
                    $targetKind,
                    $targetId,
                    $kind,
                    true
                );
                if ($existing !== null) {
                    return ['row' => $existing, 'status' => 'existing'];
                }

                if ($kind === 'stand_behind') {
                    $this->assertStandBehindSlotAvailable($attestorUserId);
                }

                $orderInTarget = $this->repo->nextOrderInTarget($targetKind, $targetId);

                // Cast-time weight composition (PR-4 + PR-7). All three
                // multipliers are pure read-side functions over committed
                // state; computed inside the same transaction-locked
                // region as the insert so a concurrent reverse-cast can't
                // slip in between the multiplier checks and the row write.
                // Captured in weight_at_time per §J.4 ledger semantics —
                // later wallet aging, reverse revokes, or cohort changes
                // do NOT retroactively reweight this row.
                $walletAgeMult   = $this->walletAgeWeighter->weightFor($attestorUserId);
                // ⚠ Detection and weight effect are now SEPARATE. The
                // observation is recorded either way; the multiplier is
                // baseline for ordinary reciprocity. One reverse-lookup:
                // isReciprocal() reads, multiplierFor() is pure.
                $isReciprocal    = $this->reciprocityResolver->isReciprocal(
                    $attestorUserId,
                    $targetKind,
                    $targetId
                );
                $reciprocityMult = ReciprocityPenaltyResolver::multiplierFor($isReciprocal);
                // ⚠ Detection and weight effect are SEPARATE here too. The
                // ratio is measured and recorded either way; the multiplier
                // is baseline. Same two reads as before: overlapRatio()
                // reads, the two helpers are pure.
                $cohortOverlapRatio = $this->cohortOverlapDampener->overlapRatio(
                    $attestorUserId,
                    $targetKind,
                    $targetId
                );
                $cohortOverlapMult = CohortOverlapDampener::multiplierFor($cohortOverlapRatio);
                $weightAtTime = self::DEFAULT_WEIGHT
                    * $walletAgeMult
                    * $reciprocityMult
                    * $cohortOverlapMult;

                $id = $this->repo->insert(
                    $attestorUserId,
                    $targetKind,
                    $targetId,
                    $kind,
                    $weightAtTime,
                    $cleanNote,
                    $orderInTarget
                );

                $action = $kind === 'vouch'
                    ? 'attestation_vouch_created'
                    : 'attestation_stand_behind_created';
                AuditLogger::log(
                    $action,
                    $id,
                    [
                        'attestor_user_id'    => $attestorUserId,
                        'target_kind'         => $targetKind,
                        'target_id'           => $targetId,
                        'kind'                => $kind,
                        'order_in_target'      => $orderInTarget,
                        // Cast-time weight components — observability into
                        // the multipliers so closed-network testing can
                        // audit what fed into each row's weight. PR-4 +
                        // PR-7 (cohort_overlap).
                        'weight_at_time'       => $weightAtTime,
                        'wallet_age_mult'      => $walletAgeMult,
                        'reciprocity_mult'     => $reciprocityMult,
                        // ⚠ The OBSERVATION. `reciprocity_mult` used to
                        // carry this implicitly by being 0.50; at baseline
                        // it no longer distinguishes, so the fact is
                        // recorded explicitly rather than lost.
                        'reciprocity_detected' => $isReciprocal,
                        'cohort_overlap_mult'  => $cohortOverlapMult,
                        // ⚠ The OBSERVATION. `cohort_overlap_mult` used to
                        // carry this implicitly by being 0.80; at baseline
                        // it no longer distinguishes, so the measured ratio
                        // and the threshold verdict are recorded explicitly
                        // rather than lost. NULL ratio means the question
                        // did not apply (card target, self, empty cohort) —
                        // distinct from a measured 0.0.
                        'cohort_overlap_ratio'    => $cohortOverlapRatio,
                        'cohort_overlap_detected' => CohortOverlapDampener::isHighOverlap($cohortOverlapRatio),
                    ],
                    'attestation',
                    $attestorUserId
                );

                $row = $this->repo->findOneById($id);
                return ['row' => $row, 'status' => 'created'];
            });
        } finally {
            AdvisoryLock::release($targetLockKey);
            AdvisoryLock::release($attestorLockKey);
        }

        $row    = $result['row'];
        $status = $result['status'];
        if (!is_object($row)) {
            throw new AttestationException(
                AttestationException::CODE_INTERNAL,
                'Attestation created but row read failed.',
                500
            );
        }

        if ($status === 'created') {
            $rowId = (int) ($row->id ?? 0);
            CacheManager::invalidateAttestationTargetCaches(
                $targetKind,
                $targetId,
                $attestorUserId,
                $targetOwnerId,
                'attestation_cast'
            );
            if ($rowId > 0) {
                do_action(
                    'bcc_attestation_created',
                    $attestorUserId,
                    $rowId,
                    $targetKind,
                    $targetId,
                    $kind,
                    $targetOwnerId
                );
            }
        }

        return $this->buildCastResponse($row, $status);
    }

    /**
     * Revoke an attestation per `DELETE /bcc/v1/me/attestations/:id`
     * (§J.3). Soft-delete (sets revoked_at) — preserves historical
     * continuity per §J.4 audit integrity rule.
     *
     * Idempotent: re-DELETE on an already-revoked row returns 200 with
     * the existing revoked_at — no audit row, no notification, no
     * cache invalidation. Per §I1 destructive-mutation-hardening
     * invariant 1, "audit on real state transition only."
     *
     * Per §J.3 — no reputation-score impact on the attestor. Revoking
     * is signal of changing assessment, not punishment.
     *
     * @return array<string, mixed> §J.3 response shape
     */
    public function revoke(int $attestorUserId, int $attestationId): array
    {
        if ($attestorUserId <= 0 || $attestationId <= 0) {
            throw new AttestationException(
                AttestationException::CODE_INVALID_REQUEST,
                'Invalid request.',
                400
            );
        }

        $row = $this->repo->findOneById($attestationId);
        if ($row === null) {
            throw new AttestationException(
                AttestationException::CODE_NOT_FOUND,
                'Attestation not found.',
                404
            );
        }
        if ((int) ($row->attestor_user_id ?? 0) !== $attestorUserId) {
            throw new AttestationException(
                AttestationException::CODE_FORBIDDEN,
                'You can only revoke your own attestations.',
                403
            );
        }

        $targetKind = (string) ($row->target_kind ?? '');
        $targetId   = (int) ($row->target_id ?? 0);
        $kind       = (string) ($row->kind ?? '');

        $existingRevokedAt = $row->revoked_at ?? null;
        if (is_string($existingRevokedAt) && $existingRevokedAt !== '') {
            // Already revoked — return existing without re-firing side
            // effects. Idempotency per §J.3.
            return $this->buildRevokeResponse($row, $attestorUserId);
        }

        $attestorLockKey = self::LOCK_PREFIX_ATTESTOR . $attestorUserId;
        if (!AdvisoryLock::acquire($attestorLockKey, self::LOCK_WAIT_SECS)) {
            throw new AttestationException(
                AttestationException::CODE_RATE_LIMITED,
                'Attestation system is busy. Please try again in a moment.',
                429
            );
        }

        try {
            $transitioned = TransactionManager::run(function () use (
                $attestationId, $attestorUserId, $targetKind, $targetId, $kind
            ): bool {
                $changed = $this->repo->softRevoke($attestationId, $attestorUserId);
                if ($changed) {
                    AuditLogger::log(
                        'attestation_revoked',
                        $attestationId,
                        [
                            'target_kind' => $targetKind,
                            'target_id'   => $targetId,
                            'kind'        => $kind,
                        ],
                        'attestation',
                        $attestorUserId
                    );
                }
                return $changed;
            });
        } finally {
            AdvisoryLock::release($attestorLockKey);
        }

        if ($transitioned) {
            $targetOwnerId = self::resolveTargetOwnerUserId($targetKind, $targetId);
            CacheManager::invalidateAttestationTargetCaches(
                $targetKind,
                $targetId,
                $attestorUserId,
                $targetOwnerId,
                'attestation_revoke'
            );
            do_action(
                'bcc_attestation_revoked',
                $attestorUserId,
                $attestationId,
                $targetKind,
                $targetId,
                $kind,
                $targetOwnerId
            );
        }

        $fresh = $this->repo->findOneById($attestationId);
        return $this->buildRevokeResponse($fresh ?? $row, $attestorUserId);
    }

    /**
     * Reaffirm an attestation per `POST /bcc/v1/me/attestations/:id/reaffirm`
     * (§J.2.1). Refreshes `reaffirmed_at` — Slice E uses this as the
     * decay-curve baseline so the attestation's effective age resets
     * to zero. V1 Slice C just records the timestamp + audit; the
     * synthesis math lands in Slice E.
     *
     * Cannot reaffirm a revoked attestation — 409 with the locked
     * `bcc_attestation_revoked` code.
     *
     * @return array<string, mixed> §J.2.1 response shape
     */
    public function reaffirm(int $attestorUserId, int $attestationId): array
    {
        if ($attestorUserId <= 0 || $attestationId <= 0) {
            throw new AttestationException(
                AttestationException::CODE_INVALID_REQUEST,
                'Invalid request.',
                400
            );
        }

        $row = $this->repo->findOneById($attestationId);
        if ($row === null) {
            throw new AttestationException(
                AttestationException::CODE_NOT_FOUND,
                'Attestation not found.',
                404
            );
        }
        if ((int) ($row->attestor_user_id ?? 0) !== $attestorUserId) {
            throw new AttestationException(
                AttestationException::CODE_FORBIDDEN,
                'You can only reaffirm your own attestations.',
                403
            );
        }
        $existingRevokedAt = $row->revoked_at ?? null;
        if (is_string($existingRevokedAt) && $existingRevokedAt !== '') {
            throw new AttestationException(
                AttestationException::CODE_REVOKED,
                'Cannot reaffirm a revoked attestation.',
                409
            );
        }

        $targetKind = (string) ($row->target_kind ?? '');
        $targetId   = (int) ($row->target_id ?? 0);
        $kind       = (string) ($row->kind ?? '');

        // A reaffirm RENEWS the vouch (decay reset, owner belled), so it owes
        // the cast's rules, in the cast's order and with its answers:
        //   - the attestor may attest at all (not suspended — unknown
        //     included — and not a New Member);
        //   - the target still exists and is still attestable by them.
        //     Otherwise a row cast before those rules (on a feed post, on a
        //     member they can no longer view, across a later block) could be
        //     renewed forever; the same 404 a cast answers;
        //   - it is not their own: a member who came to own the page they
        //     once vouched for cannot keep renewing a self-vouch (§N7);
        //   - the attestor is in good standing (Neutral or better, the hint
        //     worded for the row's kind) and not fraud-flagged: a sub-Neutral
        //     or HIGH-fraud member cannot keep renewing old vouches and
        //     backings either.
        self::assertAttestorMayAttest($attestorUserId);
        $targetOwnerId = self::resolveTargetOwnerUserId($targetKind, $targetId);
        if ($targetOwnerId <= 0) {
            throw new AttestationException(
                AttestationException::CODE_NOT_FOUND,
                'Target not found.',
                404
            );
        }
        self::assertTargetAttestable($attestorUserId, $targetKind, $targetId);
        self::assertNotSelfTarget($targetKind, $targetId, $attestorUserId);
        $this->assertAttestorInGoodStanding($attestorUserId, $kind);
        $this->assertFraudClear($attestorUserId);

        $attestorLockKey = self::LOCK_PREFIX_ATTESTOR . $attestorUserId;
        if (!AdvisoryLock::acquire($attestorLockKey, self::LOCK_WAIT_SECS)) {
            throw new AttestationException(
                AttestationException::CODE_RATE_LIMITED,
                'Attestation system is busy. Please try again in a moment.',
                429
            );
        }

        try {
            $transitioned = TransactionManager::run(function () use (
                $attestationId, $attestorUserId, $targetKind, $targetId, $kind
            ): bool {
                $changed = $this->repo->markReaffirmed($attestationId, $attestorUserId);
                if ($changed) {
                    AuditLogger::log(
                        'attestation_reaffirmed',
                        $attestationId,
                        [
                            'target_kind' => $targetKind,
                            'target_id'   => $targetId,
                            'kind'        => $kind,
                        ],
                        'attestation',
                        $attestorUserId
                    );
                }
                return $changed;
            });
        } finally {
            AdvisoryLock::release($attestorLockKey);
        }

        if (!$transitioned) {
            // Race: revoke landed between the pre-check and the UPDATE.
            // Surface as 409 — the row is now revoked, no new state.
            throw new AttestationException(
                AttestationException::CODE_REVOKED,
                'Attestation was revoked while you were reaffirming it.',
                409
            );
        }

        CacheManager::invalidateAttestationTargetCaches(
            $targetKind,
            $targetId,
            $attestorUserId,
            $targetOwnerId,
            'attestation_reaffirm'
        );
        do_action(
            'bcc_attestation_reaffirmed',
            $attestorUserId,
            $attestationId,
            $targetKind,
            $targetId,
            $kind,
            $targetOwnerId
        );

        $fresh = $this->repo->findOneById($attestationId);
        return $this->buildReaffirmResponse($fresh ?? $row);
    }

    /**
     * Revoke the attestor's active attestation of a given kind on a
     * target, resolved by (attestor, target_kind, target_id, kind)
     * rather than by attestation id. Convenience for callers that hold
     * the target identity but not the row id (e.g. the legacy /revoke-
     * endorsement REST surface, which only carries page_id).
     *
     * Resolves the active row, then routes through the full revoke() so
     * the soft-delete, audit row, cache invalidation, and
     * bcc_attestation_revoked event (which re-folds the entity score)
     * all fire identically to an id-addressed revoke. Returns false when
     * there is no active row to revoke (idempotent no-op).
     *
     * @return bool True iff an active attestation was revoked.
     */
    public function revokeByTarget(
        int $attestorUserId,
        string $targetKind,
        int $targetId,
        string $kind
    ): bool {
        if ($attestorUserId <= 0 || $targetId <= 0) {
            return false;
        }
        $existing = $this->repo->findActiveOneByAttestorTargetKind(
            $attestorUserId,
            $targetKind,
            $targetId,
            $kind,
            false
        );
        if ($existing === null) {
            return false;
        }
        $id = isset($existing->id) ? (int) $existing->id : 0;
        if ($id <= 0) {
            return false;
        }
        $this->revoke($attestorUserId, $id);
        return true;
    }

    /**
     * Resolve the §J.1 entity-card target_kind for a peepso-page id by
     * reading its `_bcc_page_type` meta and mapping through the canonical
     * PageTypeMap (single source of truth shared with CardViewService /
     * WatchingService). Returns one of validator_card / project_card /
     * creator_card, or null when the page isn't an entity card kind
     * (member self-pages and unrecognized types fall through to null).
     * A page with NO stored type is a legacy project page
     * (PageTypeMap::effectivePageType), exactly as its card renders it, so
     * the cast-path target check accepts the project_card its card offers.
     *
     * Entity endorse/vouch only ever targets entity cards — the REST
     * /endorse handler uses this to reject non-entity page ids.
     */
    public static function targetKindForPage(int $pageId): ?string
    {
        if ($pageId <= 0) {
            return null;
        }
        $pageType = (string) get_post_meta($pageId, '_bcc_page_type', true);
        $cardKind = PageTypeMap::kindForStoredPageType($pageType);
        if ($cardKind === null) {
            return null;
        }
        return match ($cardKind) {
            'validator' => 'validator_card',
            'project'   => 'project_card',
            'creator'   => 'creator_card',
            default     => null,
        };
    }

    // ──────────────────────────────────────────────────────────────────
    // Slot enforcement (private) — §J.1 bandwidth model
    // ──────────────────────────────────────────────────────────────────

    /**
     * Throw `bcc_attestation_bandwidth_exhausted` when the attestor has
     * no Backing slot available. Caller (cast()) is responsible
     * for being inside the per-attestor advisory lock — that's what
     * makes "count_used vs. limit" a serializable read.
     *
     * The body's `slot_holders[]` carries the current active rows so
     * the FE can render a "drop one to add one" picker without an
     * extra round-trip. V1 emits a lean shape (id, kind, target_kind,
     * target_id, created_at, context_note); the FE resolves the
     * target's display info via existing entity endpoints.
     */
    private function assertStandBehindSlotAvailable(int $attestorUserId): void
    {
        // F-469: the slot baseline depends on the tier; one that could not
        // be read is unavailable, never the neutral baseline.
        $tier = $this->reputationRepo->getTierOrUnknown($attestorUserId);
        if ($tier === null) {
            throw self::standingNotChecked();
        }
        $baseline  = self::standBehindBaselineFor($tier);
        $graduated = $this->resolveGraduatedSlots($attestorUserId); // §J.1 (Slice 4)
        $total     = $baseline + $graduated;
        $used      = $this->repo->countActiveStandBehindByAttestor($attestorUserId);

        if ($used < $total) {
            return;
        }

        // Exhausted — build the picker payload from the active set.
        $holders = $this->buildSlotHolders($attestorUserId);

        $message = $total === 0
            ? 'Reach Neutral standing to back operators.'
            : sprintf(
                "You're backing your maximum of %d operators. Free a slot by revoking one to add another.",
                $total
            );

        throw new AttestationException(
            AttestationException::CODE_BANDWIDTH_EXHAUSTED,
            $message,
            409,
            [
                'slot_holders'           => $holders,
                'slots_total'            => $total,
                'slots_used'             => $used,
            ]
        );
    }

    /**
     * Read the active Backing rows for an attestor, shaped for
     * the §J.2 `slot_holders[]` picker. Bounded by the §J.1 tier max
     * (Elite=7, plus future graduated cap → 10); reads at most that
     * many rows via AttestationRepository::listActiveStandBehindByAttestor.
     *
     * Each row carries a server-rendered `target_label` + `target_link`
     * (per §A2) so the FE picker renders without a follow-up display
     * fetch. The label + link are intentionally minimal — the picker's
     * emotional frame is "Which of these commitments still reflects my
     * assessment?" not a tactical overview, so the FE doesn't need
     * dense metadata to support the decision.
     *
     * @return list<array{
     *   id: int,
     *   kind: string,
     *   target_kind: string,
     *   target_id: int,
     *   target_label: string,
     *   target_link: string,
     *   created_at: string,
     *   context_note: string|null
     * }>
     */
    private function buildSlotHolders(int $attestorUserId): array
    {
        if ($attestorUserId <= 0) {
            return [];
        }
        $rows = $this->repo->listActiveStandBehindByAttestor($attestorUserId);
        $out  = [];
        foreach ($rows as $row) {
            $id          = isset($row->id) ? (int) $row->id : 0;
            $kind        = isset($row->kind) ? (string) $row->kind : '';
            $targetKind  = isset($row->target_kind) ? (string) $row->target_kind : '';
            $targetId    = isset($row->target_id) ? (int) $row->target_id : 0;
            $createdAt   = isset($row->created_at) ? (string) $row->created_at : '';
            $contextNote = isset($row->context_note) && is_string($row->context_note) && $row->context_note !== ''
                ? (string) $row->context_note
                : null;

            if ($id <= 0 || $targetId <= 0 || $kind !== 'stand_behind') {
                continue;
            }
            $display = self::resolveTargetDisplay($targetKind, $targetId);
            $out[] = [
                'id'           => $id,
                'kind'         => $kind,
                'target_kind'  => $targetKind,
                'target_id'    => $targetId,
                'target_label' => $display['label'],
                'target_link'  => $display['link'],
                'created_at'   => $createdAt !== '' ? self::formatIso($createdAt) : '',
                'context_note' => $contextNote,
            ];
        }
        return $out;
    }

    /**
     * Server-rendered (per §A2) display label + relative link for a
     * (target_kind, target_id) pair. Used by the §J.2 slot_holders[]
     * picker payload so the FE renders the picker without a follow-up
     * display fetch.
     *
     * Conventions:
     *   - user_profile → label = "@{handle}"; link = "/u/{handle}"
     *   - validator_card → label = post_title; link = "/v/{slug}"
     *   - project_card   → label = post_title; link = "/p/{slug}"
     *   - creator_card   → label = post_title; link = "/c/{slug}"
     *
     * Missing target (deleted user / unpublished post) returns empty
     * strings — the FE renders the row with the kind label only,
     * never crashes.
     *
     * @return array{label: string, link: string}
     */
    private static function resolveTargetDisplay(string $targetKind, int $targetId): array
    {
        $empty = ['label' => '', 'link' => ''];
        if ($targetId <= 0) {
            return $empty;
        }

        if ($targetKind === 'user_profile') {
            $user = get_userdata($targetId);
            if (!($user instanceof \WP_User)) {
                return $empty;
            }
            $handle     = \BCC\Trust\Core\Support\PublicIdentity::handle($targetId, get_user_meta($targetId, 'bcc_handle', true));
            if ($handle === '') {
                return $empty;
            }
            return [
                'label' => '@' . $handle,
                'link'  => '/u/' . $handle,
            ];
        }

        $post = get_post($targetId);
        if (!($post instanceof \WP_Post) || $post->post_status !== 'publish') {
            return $empty;
        }
        $slug  = (string) $post->post_name;
        $title = (string) $post->post_title;
        $prefix = match ($targetKind) {
            'validator_card' => '/v/',
            'project_card'   => '/p/',
            'creator_card'   => '/c/',
            default          => null,
        };
        if ($prefix === null || $slug === '') {
            return ['label' => $title, 'link' => ''];
        }
        return [
            'label' => $title !== '' ? $title : ('#' . $targetId),
            'link'  => $prefix . $slug,
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Roster read — §J.4 GET /entities/:target_kind/:target_id/attestations
    // ──────────────────────────────────────────────────────────────────

    /**
     * §J.4 roster view-model composer.
     *
     * Three locked discipline points the composer enforces:
     *
     *   - §J.4.1 synthesis invisibility: per-attestation `weight_at_time`
     *     and `decayed_weight` are stripped from the response. The
     *     server uses them for ORDER BY at the repo layer; the wire
     *     surface NEVER sees the number.
     *   - §J.3.2 asymmetric display: public roster rows carry only
     *     the categorical `reliability_standing` enum + the
     *     positive-only `badges[]` catalogue. No numeric reliability,
     *     no negative-tier badges (V1 catalogue is positive-only by
     *     construction; even an attestor in Caution tier renders with
     *     a "newly_active" baseline standing rather than a stigma
     *     marker).
     *   - Equal row treatment: the composer does NOT pre-sort or
     *     up-weight Highly-Reliable attestors. The FE renders rows
     *     in the order received; server-side ORDER BY by sort mode
     *     produces the ranking transparently without elevating
     *     individual rows visually.
     *
     * V1 baselines (Slice E computes real values, contract-stable shape):
     *   - attestor.is_dormant = false
     *   - attestor.reliability_standing = 'newly_active'
     *   - attestor.badges = []
     *
     * Deleted-attestor rows are silently dropped — the attestation
     * history is preserved at the DB layer (revoked_at is the audit
     * marker; account deletion is separate), but rendering a
     * "[deleted]" row would create UX awkwardness and the contract
     * doesn't model that state. Slice E reconsiders.
     *
     * `complete` is true only when `items` holds EVERY attestation the
     * request asks for: the first page, everything fits on it, no row was
     * dropped for any reason, and both reads worked. A member may see every
     * attestor a signed-out visitor may see, so a complete signed-out answer
     * is the answer every member would get, and a copy of it may be shown to
     * them. It never says WHY something is missing.
     *
     * @param array{
     *   kind?: string,
     *   include_revoked?: bool,
     *   sort?: string,
     *   page?: int,
     *   per_page?: int
     * } $options
     * @return array{
     *   items: list<array<string, mixed>>,
     *   summary: array{vouch_count: int, stand_behind_count: int},
     *   pagination: array{page: int, per_page: int, total_pages: int, has_more: boolean},
     *   complete: bool
     * }
     */
    public function getForTarget(
        string $targetKind,
        int $targetId,
        array $options = []
    ): array {
        $empty = [
            'items'      => [],
            'summary'    => ['vouch_count' => 0, 'stand_behind_count' => 0],
            'pagination' => [
                'page'        => 1,
                'per_page'    => 24,
                'total_pages' => 0,
                'has_more'    => false,
            ],
            'complete'   => false,
        ];

        if (!in_array($targetKind, AttestationRepository::TARGET_KINDS, true)) {
            return $empty;
        }
        if ($targetId <= 0) {
            return $empty;
        }

        $page    = isset($options['page']) ? max(1, min(20, (int) $options['page'])) : 1;
        $perPage = isset($options['per_page']) ? max(1, min(50, (int) $options['per_page'])) : 24;

        $kind = isset($options['kind']) && in_array($options['kind'], AttestationRepository::KINDS, true)
            ? $options['kind']
            : 'all';

        try {
            $rows     = $this->repo->listByTarget($targetKind, $targetId, [
                'kind'            => $kind,
                'include_revoked' => !empty($options['include_revoked']),
                'sort'            => isset($options['sort']) && is_string($options['sort'])
                    ? $options['sort']
                    : 'decayed_weight',
                'page'            => $page,
                'per_page'        => $perPage,
            ]);
            $complete = $page === 1 && count($rows) < $perPage;
        } catch (RepositoryReadFailure) {
            // Logged by the repository. The page still opens, with an empty
            // list that does not pass for "nobody".
            $rows     = [];
            $complete = false;
        }

        $items  = [];
        $active = 0;
        foreach ($rows as $row) {
            $attestorId = isset($row->attestor_user_id) ? (int) $row->attestor_user_id : 0;
            if ($attestorId <= 0) {
                continue;
            }
            $attestor = self::buildAttestorMiniView(
                $attestorId,
                $this->reputationRepo,
                $this->dormancyDetector
            );
            if ($attestor === null) {
                // Deleted attestor, or one THIS viewer may not see — drop
                // the row (the attestation stays in DB and still counts in
                // `summary` and every score; this is display only).
                continue;
            }

            $id            = isset($row->id) ? (int) $row->id : 0;
            $kindStr       = isset($row->kind) ? (string) $row->kind : '';
            $orderInTarget = isset($row->attestation_order_in_target)
                ? (int) $row->attestation_order_in_target
                : 0;
            $createdAtRaw  = isset($row->created_at) ? (string) $row->created_at : '';
            $revokedAtRaw  = isset($row->revoked_at) && is_string($row->revoked_at) && $row->revoked_at !== ''
                ? (string) $row->revoked_at
                : null;
            $contextNote   = isset($row->context_note) && is_string($row->context_note) && $row->context_note !== ''
                ? (string) $row->context_note
                : null;

            $items[] = [
                'id'                    => $id,
                'kind'                  => $kindStr,
                'attestor'              => $attestor,
                'is_pre_consensus_pick' => self::isPreConsensusPick($kindStr, $orderInTarget),
                'attestation_order'     => $orderInTarget,
                'context_note'          => $contextNote,
                'created_at'            => $createdAtRaw !== '' ? self::formatIso($createdAtRaw) : '',
                'revoked_at'            => $revokedAtRaw !== null ? self::formatIso($revokedAtRaw) : null,
            ];
            if ($revokedAtRaw === null) {
                $active++;
            }
        }

        $counts    = $this->repo->countByTarget($targetKind, $targetId);
        $totalRows = (int) $counts['total'];

        // The two reads must agree: a failed count answers zeros, and a vouch
        // given or taken back between them would leave the totals beside a
        // list that says something else.
        $complete = $complete
            && count($items) === count($rows)
            && $active === (int) $counts[$kind === 'all' ? 'total' : $kind . '_count'];

        // total_pages: ceil(total / per_page), at least 1 page when
        // there's at least one row, 0 when the target has nothing.
        // Note: total counts ACTIVE rows only — when include_revoked
        // is true and revoked rows return on later pages, the
        // pagination is a soft over-estimate. Acceptable V1; Slice E
        // can split count when needed.
        $totalPages = $totalRows > 0 ? (int) ceil($totalRows / $perPage) : 0;
        $hasMore    = ($page * $perPage) < $totalRows;

        return [
            'items'   => $items,
            'summary' => [
                'vouch_count'        => (int) $counts['vouch_count'],
                'stand_behind_count' => (int) $counts['stand_behind_count'],
            ],
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => $totalPages,
                'has_more'    => $hasMore,
            ],
            'complete'   => $complete,
        ];
    }

    /**
     * §J.4 attestor mini-view per contract row schema. Returns null
     * when the user no longer exists (caller drops the row).
     *
     * Slice E activations (PR-6):
     *   - `is_dormant` now reflects the real `DormancyDetector` output
     *     (60-day window over last_login + attestation activity). The
     *     FE renders the INACTIVE marker conditionally — purely a
     *     backend swap-in.
     *
     * V1 baselines (still hardcoded — gated by §J.10 q14 "public
     * surface SELF-ONLY in V1" until V2 expansion opens them):
     *   - `reliability_standing = 'newly_active'` for every row. The
     *     positive-only catalogue per §J.3.2 means an operator in a
     *     low-tier reliability state renders as "newly_active" anyway,
     *     so the public roster carries no information leak. The real
     *     standing is computed by `ReliabilityStandingComputer` and
     *     surfaced on `/me/reliability` (self-only) per PR-6.
     *   - `badges = []` for every row. Per-attestor badges
     *     (e.g. Early Read) ship with the §J.3.2.1 outcome
     *     classifier in Slice E.4+.
     *
     * The numeric `reputation_score` IS surfaced (per the locked
     * §J.4 row shape) — that's the existing public score, distinct
     * from the operator_reliability sub-track which stays self-only.
     *
     * @return array{
     *   id: int,
     *   handle: string,
     *   display_name: string,
     *   avatar_url: string,
     *   reputation_score: int,
     *   reliability_standing: string,
     *   badges: list<string>,
     *   is_dormant: bool
     * }|null
     */
    private static function buildAttestorMiniView(
        int $userId,
        ReputationRepository $reputationRepo,
        DormancyDetector $dormancyDetector
    ): ?array {
        if ($userId <= 0) {
            return null;
        }
        $user = get_userdata($userId);
        if (!($user instanceof \WP_User)) {
            return null;
        }

        // May the CURRENT viewer see this attestor at all? ONE rule, the
        // profile gate (ProfileAccess::canViewProfile: the F-02 profile
        // ladder + F-182 suspension, owner and admin exemptions). Without
        // it an anonymous visitor read the handle, name, avatar and score
        // of attestors whose profile is private to them. The profile vouch
        // line's "Top vouched by" uses the same rule. `hide_from_search` is
        // deliberately NOT applied: it hides a member from search and the
        // directory, and a roster is neither (user decision).
        if (!\BCC\Trust\Core\Support\ProfileAccess::canViewProfile($userId)) {
            return null;
        }

        $identity    = \BCC\Trust\Core\Support\PublicIdentity::forUser($user);
        $handle      = $identity['handle'];
        $displayName = $identity['display_name'];

        // Cached seam (honors the avatar-change bust hook), not raw get_avatar_url.
        $avatarUrl = \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrl($userId);

        $score = (int) round($reputationRepo->getScore($userId));

        // Dormancy: real value as of PR-6. Tracks last_login + recent
        // attestation activity over a 60-day window (plan §12 q9).
        $isDormant = $dormancyDetector->isDormant($userId);

        return [
            'id'                   => $userId,
            'handle'               => $handle,
            'display_name'         => $displayName,
            'avatar_url'           => $avatarUrl,
            'reputation_score'     => $score,
            // Still hardcoded — §J.10 q14 gates public reliability_standing
            // + badges to SELF-ONLY in V1. Real values surface on
            // /me/reliability via ReliabilityStandingComputer. V2 expansion
            // opens these to third-party rows.
            'reliability_standing' => 'newly_active',
            'badges'               => [],
            'is_dormant'           => $isDormant,
        ];
    }

    /**
     * §J.3.2.1 pre-consensus pick marker (PUBLIC roster boolean). A
     * stand_behind whose attestation_order_in_target falls in the
     * early-conviction band (1st + the 2nd–5th tier) is an early read.
     * Vouch is abundant; the marker is reserved for the scarcer signal
     * where ordering actually matters.
     *
     * The band edge is BCC_RELIABILITY_PRECONSENSUS_MAX_ORDER (default 5),
     * the same band that gates the SELF-ONLY early_read_accuracy sub-track —
     * keeping the public marker and the private metric on one definition.
     * (This boolean is public; the numeric early_read_accuracy is not.)
     */
    private static function isPreConsensusPick(string $kind, int $orderInTarget): bool
    {
        if ($kind !== 'stand_behind') {
            return false;
        }
        $maxOrder = (int) apply_filters('bcc_reliability_preconsensus_max_order', BCC_RELIABILITY_PRECONSENSUS_MAX_ORDER);
        return $orderInTarget > 0 && $orderInTarget <= $maxOrder;
    }

    /**
     * Tier → stand_behind baseline slot count. §J.1 bandwidth model.
     */
    private static function standBehindBaselineFor(string $tier): int
    {
        return self::STAND_BEHIND_BASELINE_SLOTS[$tier] ?? 0;
    }

    /**
     * §J.1 slot-graduation ladder — PURE, no I/O, fully unit-testable.
     *
     * Returns the number of BONUS stand_behind slots an operator has earned
     * ABOVE their tier baseline. Graduation requires SUSTAINED reliability:
     * only 'highly_reliable' or 'consistent' standings graduate at all
     * ('newly_active' → 0 regardless of count — a high accurate-count with an
     * unproven standing earns nothing). The ladder is keyed on the operator's
     * cumulative ACCURATE-attestation count:
     *   accurateCount ≥ $t3 → 3, ≥ $t2 → 2, ≥ $t1 → 1, else 0,
     * then clamped to $maxBonus (the §J.1 "+3 above baseline" cap → Elite
     * baseline 7 + 3 = the 8th–10th slots).
     */
    public static function graduatedSlotsFor(
        string $standing,
        int $accurateCount,
        int $t1,
        int $t2,
        int $t3,
        int $maxBonus
    ): int {
        if ($standing !== 'highly_reliable' && $standing !== 'consistent') {
            return 0;
        }

        $graduated = 0;
        if ($accurateCount >= $t3) {
            $graduated = 3;
        } elseif ($accurateCount >= $t2) {
            $graduated = 2;
        } elseif ($accurateCount >= $t1) {
            $graduated = 1;
        }

        return max(0, min($graduated, $maxBonus));
    }

    /**
     * Resolve the operator's earned graduated stand_behind slots (§J.1).
     *
     * Reads the nightly reliability cache for the operator's standing + the
     * positive-outcome ("accurate") count, falling back to a LIVE
     * classifyForAttestor on a cache miss so a never-swept operator still
     * gets the slots they've earned. Per §5 / Slice 3 the read path NEVER
     * writes the cache — the cron owns all writes.
     *
     * "accurateCount" = the positive outcomes (further-attested +
     * clean-and-active + disputed-and-dismissed), excluding disputed-upheld.
     */
    private function resolveGraduatedSlots(int $attestorUserId): int
    {
        $standing      = 'newly_active';
        $accurateCount = 0;

        $cached = $this->reliabilityCacheRepo->getByUserId($attestorUserId);
        if ($cached !== null) {
            $standing      = isset($cached->reliability_standing) ? (string) $cached->reliability_standing : 'newly_active';
            $accurateCount = (isset($cached->targets_received_further_attestations) ? (int) $cached->targets_received_further_attestations : 0)
                + (isset($cached->targets_clean_and_active) ? (int) $cached->targets_clean_and_active : 0)
                + (isset($cached->targets_disputed_and_dismissed) ? (int) $cached->targets_disputed_and_dismissed : 0);
        } else {
            $classification = $this->outcomeClassifier->classifyForAttestor($attestorUserId);
            $standing = ReliabilityStandingComputer::fromReliability(
                $classification['reliability'],
                $classification['counted'],
                (float) apply_filters('bcc_reliability_highly_min', BCC_RELIABILITY_HIGHLY_MIN),
                (float) apply_filters('bcc_reliability_consistent_min', BCC_RELIABILITY_CONSISTENT_MIN),
                (int) apply_filters('bcc_reliability_min_for_standing', BCC_RELIABILITY_MIN_FOR_STANDING)
            );
            $outcomes = $classification['track_record']['outcomes'];
            $accurateCount = $outcomes['targets_received_further_attestations']
                + $outcomes['targets_clean_and_active']
                + $outcomes['targets_disputed_and_dismissed'];
        }

        return self::graduatedSlotsFor(
            $standing,
            $accurateCount,
            (int) apply_filters('bcc_slot_graduation_t1', BCC_SLOT_GRADUATION_T1),
            (int) apply_filters('bcc_slot_graduation_t2', BCC_SLOT_GRADUATION_T2),
            (int) apply_filters('bcc_slot_graduation_t3', BCC_SLOT_GRADUATION_T3),
            (int) apply_filters('bcc_slot_graduation_max', BCC_SLOT_GRADUATION_MAX)
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // §J.5 self-mirror reliability — GET /me/reliability
    // ──────────────────────────────────────────────────────────────────

    /**
     * Build the §J.5 self-mirror payload for the signed-in operator.
     *
     * Three buckets of fields:
     *
     *   1. **Live-counted** (real values today):
     *      - `since_attestation_count` — lifetime cast count
     *        from `bcc_trust_attestations`.
     *      - `stand_behind_allocation.slots_total` — tier baseline.
     *      - `stand_behind_allocation.slots_used` — active stand_behind
     *        rows for this attestor.
     *
     *   2. **V1 baselines** (Slice E populates):
     *      - `operator_reliability = 0.0`
     *      - `reliability_standing = 'newly_active'`
     *      - `track_record.total_attestations = 0` (outcome classifier
     *        is Slice E)
     *      - `track_record.outcomes.*  = 0` (same)
     *      - `trends.reliability_30d_ago = 0.0`
     *      - `trends.reliability_90d_ago = 0.0`
     *      - `trends.direction = 'steady'`
     *      - `stand_behind_allocation.slots_recyclable_count = 0`
     *        (decay-curve crossing is Slice E)
     *      - `stand_behind_allocation.next_slot_unlocks_at = null`
     *        (graduated bonus tracker is Slice E)
     *
     *   3. **Self-only**: caller (MeReliabilityEndpoint) enforces
     *      `viewerId === $userId`. The shape includes the numeric
     *      `operator_reliability` per §J.3.2 asymmetric-display rule
     *      — this surface IS the asymmetry, the operator sees their
     *      own number while it stays out of third-party responses.
     *
     * Slice E will refactor this method to read-cache-first via
     * `bcc_attestor_reliability_cache` and fall through to a live
     * compute on cache miss. The current implementation is the
     * fall-through path's V1 baseline.
     *
     * @return array{
     *   operator_reliability: float,
     *   consensus_reliability: float,
     *   early_read_accuracy: float,
     *   reliability_standing: string,
     *   since_attestation_count: int,
     *   stand_behind_allocation: array{
     *     slots_total: int,
     *     slots_used: int,
     *     slots_recyclable_count: int,
     *     next_slot_unlocks_at: string|null
     *   },
     *   track_record: array{
     *     total_attestations: int,
     *     outcomes: array{
     *       targets_disputed_and_upheld: int,
     *       targets_disputed_and_dismissed: int,
     *       targets_received_further_attestations: int,
     *       targets_clean_and_active: int
     *     }
     *   },
     *   trends: array{
     *     reliability_30d_ago: float,
     *     reliability_90d_ago: float,
     *     direction: string
     *   },
     *   divergence_state: string|null,
     *   explainer: array{state: string|null, headline: string, body: string}
     * }
     */
    public function getReliabilityFor(int $userId): array
    {
        if ($userId <= 0) {
            return self::emptyReliabilityPayload();
        }

        $tier         = $this->reputationRepo->getTier($userId);
        $baselineSlots = self::standBehindBaselineFor($tier);
        $slotsUsed    = $this->repo->countActiveStandBehindByAttestor($userId);
        $totalCasts   = $this->repo->countAllByAttestor($userId);

        // Slice 3 — cache-first read. The nightly bcc_attestor_reliability_sweep
        // memoizes the expensive outcome-classifier output per operator. Reads
        // are READ-ONLY: a cache hit serves the headline reliability/standing/
        // count/trend cheaply; a miss falls through to a live classify so a
        // never-swept operator's self-mirror is never empty (and we do NOT
        // write the cache from the read path — the cron owns all writes).
        $cached = $this->reliabilityCacheRepo->getByUserId($userId);

        if ($cached !== null) {
            $reliability  = isset($cached->operator_reliability) ? (float) $cached->operator_reliability : 0.0;
            $standing     = isset($cached->reliability_standing) ? (string) $cached->reliability_standing : 'newly_active';
            $cachedCount  = isset($cached->attestation_count) ? (int) $cached->attestation_count : 0;
            $direction    = isset($cached->trend) ? (string) $cached->trend : 'steady';
            // Slice 4 sub-tracks (SELF-ONLY) — persisted by the nightly sweep.
            $consensusReliability = isset($cached->consensus_reliability) ? (float) $cached->consensus_reliability : 0.0;
            $earlyReadAccuracy    = isset($cached->early_read_accuracy) ? (float) $cached->early_read_accuracy : 0.0;
            // The full track_record — total + the four outcome counts — is
            // persisted by the nightly sweep, so a cache HIT serves a
            // track_record byte-identical to a cache MISS (live classify).
            $furtherCount = isset($cached->targets_received_further_attestations) ? (int) $cached->targets_received_further_attestations : 0;
            $cleanCount   = isset($cached->targets_clean_and_active) ? (int) $cached->targets_clean_and_active : 0;
            $dismissCount = isset($cached->targets_disputed_and_dismissed) ? (int) $cached->targets_disputed_and_dismissed : 0;
            $trackRecord  = [
                'total_attestations' => $cachedCount,
                'outcomes' => [
                    'targets_disputed_and_upheld'           => isset($cached->targets_disputed_and_upheld) ? (int) $cached->targets_disputed_and_upheld : 0,
                    'targets_disputed_and_dismissed'        => $dismissCount,
                    'targets_received_further_attestations' => $furtherCount,
                    'targets_clean_and_active'              => $cleanCount,
                ],
            ];
            // §J.1 accurate-count = positive outcomes (excl. disputed-upheld).
            $accurateCount = $furtherCount + $cleanCount + $dismissCount;
        } else {
            // Cache miss — live compute. The outcome classifier walks the
            // operator's active attestations, classifies each target's fate
            // since the cast, and returns the numeric reliability ∈ [0,1] +
            // the track-record outcome breakdown.
            $classification = $this->outcomeClassifier->classifyForAttestor($userId);
            $reliability    = $classification['reliability'];
            $countedCasts   = $classification['counted'];
            $trackRecord    = $classification['track_record'];
            $consensusReliability = $classification['consensus_reliability'];
            $earlyReadAccuracy    = $classification['early_read_accuracy'];

            // Standing derives from the LIVE numeric reliability + counted
            // attestations via the pure ReliabilityStandingComputer::
            // fromReliability gate. The <minForStanding gate is the
            // first-call protection.
            $standing = ReliabilityStandingComputer::fromReliability(
                $reliability,
                $countedCasts,
                (float) apply_filters('bcc_reliability_highly_min', BCC_RELIABILITY_HIGHLY_MIN),
                (float) apply_filters('bcc_reliability_consistent_min', BCC_RELIABILITY_CONSISTENT_MIN),
                (int) apply_filters('bcc_reliability_min_for_standing', BCC_RELIABILITY_MIN_FOR_STANDING)
            );

            // §J.1 accurate-count = positive outcomes (excl. disputed-upheld).
            $outcomes = $classification['track_record']['outcomes'];
            $accurateCount = $outcomes['targets_received_further_attestations']
                + $outcomes['targets_clean_and_active']
                + $outcomes['targets_disputed_and_dismissed'];

            // No cached trend on a miss — steady until the cron stamps one.
            $direction = 'steady';
        }

        // §J.1 slot graduation — bonus slots above the tier baseline, from the
        // same standing + accurate-count already resolved above (no extra read).
        $graduatedSlots = self::graduatedSlotsFor(
            $standing,
            $accurateCount,
            (int) apply_filters('bcc_slot_graduation_t1', BCC_SLOT_GRADUATION_T1),
            (int) apply_filters('bcc_slot_graduation_t2', BCC_SLOT_GRADUATION_T2),
            (int) apply_filters('bcc_slot_graduation_t3', BCC_SLOT_GRADUATION_T3),
            (int) apply_filters('bcc_slot_graduation_max', BCC_SLOT_GRADUATION_MAX)
        );

        // §J.5 divergence_state + explainer (PR-8a). Classifier runs
        // against the operator's own user_profile target — the classifier
        // translates the raw user id to the self-page id for the dispute
        // read (id-duality), so the `disputed` state now fires for members
        // with an active dispute on their self-page, same as entities.
        // null = no state (a Caution review counts on the self-page).
        // Explainer returns server-pinned headline+body per the §2.7
        // mitigation.
        $divergenceState = $this->divergenceClassifier->classify('user_profile', $userId);
        $explainer       = $this->contestedStateExplainer->explain($divergenceState);

        return [
            // Slice 2 — real numeric reliability from the outcome classifier.
            // Self-only per §J.3.2 asymmetric display: this surface IS the
            // asymmetry; the number never appears in third-party responses.
            'operator_reliability'   => $reliability,
            // Slice 4 Early Read sub-tracks — SELF-ONLY (§J.3.2.1). This /me
            // surface is the only place these surface; third-party roster /
            // card view-models keep them null/omitted.
            'consensus_reliability'  => $consensusReliability,
            'early_read_accuracy'    => $earlyReadAccuracy,
            'reliability_standing'   => $standing,
            'since_attestation_count' => $totalCasts,
            'stand_behind_allocation' => [
                'slots_total'             => $baselineSlots + $graduatedSlots,
                'slots_used'              => $slotsUsed,
                'slots_recyclable_count'  => 0,
                'next_slot_unlocks_at'    => null,
            ],
            'track_record' => $trackRecord,
            'trends' => [
                // History backfill (30d/90d) is out of scope — kept at the V1
                // baseline. `direction` is the cached week-over-week trend
                // (Slice 3), 'steady' on a cache miss.
                'reliability_30d_ago' => 0.0,
                'reliability_90d_ago' => 0.0,
                'direction'           => $direction,
            ],
            'divergence_state'        => $divergenceState,
            'explainer'               => $explainer,
        ];
    }

    /**
     * @return array{
     *   operator_reliability: float,
     *   consensus_reliability: float,
     *   early_read_accuracy: float,
     *   reliability_standing: string,
     *   since_attestation_count: int,
     *   stand_behind_allocation: array{
     *     slots_total: int,
     *     slots_used: int,
     *     slots_recyclable_count: int,
     *     next_slot_unlocks_at: string|null
     *   },
     *   track_record: array{
     *     total_attestations: int,
     *     outcomes: array{
     *       targets_disputed_and_upheld: int,
     *       targets_disputed_and_dismissed: int,
     *       targets_received_further_attestations: int,
     *       targets_clean_and_active: int
     *     }
     *   },
     *   trends: array{
     *     reliability_30d_ago: float,
     *     reliability_90d_ago: float,
     *     direction: string
     *   },
     *   divergence_state: string|null,
     *   explainer: array{state: string|null, headline: string, body: string}
     * }
     */
    private static function emptyReliabilityPayload(): array
    {
        return [
            'operator_reliability'   => 0.0,
            'consensus_reliability'  => 0.0,
            'early_read_accuracy'    => 0.0,
            'reliability_standing'   => 'newly_active',
            'since_attestation_count' => 0,
            'stand_behind_allocation' => [
                'slots_total'             => 0,
                'slots_used'              => 0,
                'slots_recyclable_count'  => 0,
                'next_slot_unlocks_at'    => null,
            ],
            'track_record' => [
                'total_attestations' => 0,
                'outcomes' => [
                    'targets_disputed_and_upheld'           => 0,
                    'targets_disputed_and_dismissed'        => 0,
                    'targets_received_further_attestations' => 0,
                    'targets_clean_and_active'              => 0,
                ],
            ],
            'trends' => [
                'reliability_30d_ago' => 0.0,
                'reliability_90d_ago' => 0.0,
                'direction'           => 'steady',
            ],
            // §J.5 PR-8a — anonymous viewers / invalid userIds get the
            // V1 baseline divergence + explainer too. The empty payload
            // is contract-stable so the FE renders without conditional
            // null checks.
            'divergence_state'        => DivergenceStateClassifier::STATE_UNTESTED,
            'explainer'               => [
                'state'    => DivergenceStateClassifier::STATE_UNTESTED,
                'headline' => 'No reads yet.',
                'body'     => "The floor hasn't formed a read on you yet — most operators sit "
                            . "here for a while. The graph doesn't grade silence as either "
                            . "good or bad; it just waits for evidence.",
            ],
        ];
    }

    // ──────────────────────────────────────────────────────────────────
    // Pre-mutation gates (private)
    // ──────────────────────────────────────────────────────────────────

    /**
     * Good standing: the attestor's tier must be Neutral or better
     * (UserViewService::GOOD_STANDING_TIERS). The gate cast() and reaffirm()
     * share; the hint is worded for the attestation's kind.
     *
     * @throws AttestationException
     */
    private function assertAttestorInGoodStanding(int $attestorUserId, string $kind): void
    {
        // F-469: a standing that could not be read is unavailable (503),
        // never the neutral default and never "Reach Neutral" either.
        $attestorTier = $this->reputationRepo->getTierOrUnknown($attestorUserId);
        if ($attestorTier === null) {
            throw self::standingNotChecked();
        }
        if (!in_array($attestorTier, UserViewService::GOOD_STANDING_TIERS, true)) {
            $verb = $kind === 'vouch'
                ? 'vouch'
                : 'back operators';
            $hint = sprintf('Reach Neutral standing to %s.', $verb);
            throw new AttestationException(
                AttestationException::CODE_INELIGIBLE,
                $hint,
                403,
                ['unlock_hint' => $hint]
            );
        }
    }

    /**
     * Block when the attestor's fraud_score is at or above the HIGH
     * threshold. Mirror of the EndorsementService pre-tx gate (line
     * 147-152) — single fraud entry point per §11 reuse rule.
     */
    private function assertFraudClear(int $attestorUserId): void
    {
        // Test-mode bypass mirrors EndorsementService — automated tests
        // create fresh accounts whose fraud_score may not yet be
        // computed; we let those through deliberately.
        if (defined('BCC_TRUST_TEST_MODE') && \BCC_TRUST_TEST_MODE) {
            return;
        }
        $info = $this->userInfoRepo->getByUserId($attestorUserId);
        if ($info === null) {
            return;
        }
        $fraudScore = isset($info->fraud_score) ? (int) $info->fraud_score : 0;
        if (defined('BCC_TRUST_FRAUD_HIGH') && $fraudScore >= (int) BCC_TRUST_FRAUD_HIGH) {
            throw new AttestationException(
                AttestationException::CODE_FRAUD_BLOCKED,
                'Your account has been flagged for unusual activity. Attestations are temporarily restricted.',
                403
            );
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // Resolution + sanitization (private)
    // ──────────────────────────────────────────────────────────────────

    /**
     * May this member attest at all? The one rule for cast(), reaffirm() and
     * the permissions, so a button and its write can never disagree. Null
     * when they may, else the reason as they read it; false when it could not
     * be read, which refuses too.
     *
     *   - Participation paths opt out of the suspension admin-bypass
     *     (Permissions::is_not_suspended intent, §M / SuspensionGateParity):
     *     a suspended member, admin included, cannot vouch or back — nor
     *     renew one. Mirrors DisputeVoteService's inline gate.
     *   - Rank Phase 5 final policy: New Members (no rank_state row) cannot
     *     perform reputation-bearing actions (§5.3). Apprentice or higher
     *     suffices — Journeyman is never required (§20.1).
     */
    private static function attestorRefusal(int $attestorUserId): string|false|null
    {
        $suspended = \BCC\Core\Permissions\Permissions::suspensionState($attestorUserId, false);
        if ($suspended === null) {
            return false;
        }
        if ($suspended) {
            return 'Your account is suspended.';
        }

        try {
            $rank = \BCC\Trust\Core\Plugin::instance()->rankStateRepository()->getForUserOrFail($attestorUserId);
        } catch (\BCC\Trust\Onchain\Repositories\RepositoryReadFailure $e) {
            return false;
        }

        return $rank === null
            ? 'Become an Apprentice to do this — post or comment, then keep it up for a day.'
            : null;
    }

    /** The attestor's suspension, rank or standing could not be read: retryable, worded as on the button. */
    private static function standingNotChecked(): AttestationException
    {
        return new AttestationException(
            AttestationException::CODE_UNAVAILABLE,
            self::STANDING_NOT_CHECKED,
            503,
            ['unlock_hint' => self::STANDING_NOT_CHECKED]
        );
    }

    /**
     * {@see self::attestorRefusal()} for a write, read fresh every time. One
     * that could not be read is a retryable 503, never an admit.
     *
     * @throws AttestationException
     */
    private static function assertAttestorMayAttest(int $attestorUserId): void
    {
        $refusal = self::attestorRefusal($attestorUserId);
        if ($refusal === false) {
            throw self::standingNotChecked();
        }
        if ($refusal !== null) {
            throw new AttestationException(
                AttestationException::CODE_INELIGIBLE,
                $refusal,
                403,
                ['unlock_hint' => $refusal]
            );
        }
    }

    /**
     * Nobody attests themselves or their own page. The website hides the
     * buttons, so this meets a hand-made request, or a reaffirm by somebody who
     * has come to own the page since. The page's owners are read
     * (PageOwnerResolver::isOwnPage()); one that can't be read is a retryable
     * 503, never an admit.
     *
     * @throws AttestationException
     */
    private static function assertNotSelfTarget(string $targetKind, int $targetId, int $attestorUserId): void
    {
        $own = $targetKind === 'user_profile'
            ? $targetId === $attestorUserId
            : \BCC\Trust\Core\Plugin::instance()->pageOwnerResolver()->isOwnPage($targetId, $attestorUserId);
        if ($own === null) {
            throw new AttestationException(
                AttestationException::CODE_UNAVAILABLE,
                MemberTargetAccess::UNAVAILABLE_MESSAGE,
                503
            );
        }
        if ($own) {
            throw new AttestationException(
                AttestationException::CODE_SELF,
                'You cannot attest on yourself.',
                422
            );
        }
    }

    /**
     * May this attestor attest this target at all? Runs after existence
     * (resolveTargetOwnerUserId): on a cast before the self-target check,
     * and on a reaffirm before anything is renewed. Every
     * refusal is the SAME 404 a missing target gets, so the answer reveals
     * nothing: not which post ids exist, not who is private or blocking.
     *
     *   - *_card       → a peepso-page whose page type maps to exactly this
     *                    target_kind (targetKindForPage, the rule the legacy
     *                    /endorse handler already applies). A feed post, a
     *                    group post or another kind of page is not a card;
     *                    vouching for one used to bell its author and feed
     *                    rank evidence. A SECRET page also has to be one
     *                    the attestor may see (PageAccess).
     *   - user_profile → MemberTargetAccess, the rule a review of a member
     *                    follows too: a member the attestor may view, with no
     *                    block in either direction. It judges the CURRENT
     *                    viewer, who is the attestor on every cast path. An
     *                    unreadable block table answers a retryable 503,
     *                    never an admit.
     *
     * @throws AttestationException
     */
    private static function assertTargetAttestable(int $attestorUserId, string $targetKind, int $targetId): void
    {
        $notFound = new AttestationException(
            AttestationException::CODE_NOT_FOUND,
            MemberTargetAccess::NOT_FOUND_MESSAGE,
            404
        );

        if ($targetKind !== 'user_profile') {
            if (get_post_type($targetId) !== 'peepso-page' || self::targetKindForPage($targetId) !== $targetKind) {
                throw $notFound;
            }
            // A SECRET page the attestor may not see (PageAccess: its author,
            // a site admin, or a member or invitee) is a page that does not
            // exist to them. Vouching for it used to bell its owner and count
            // as score evidence. A failed privacy read refuses too.
            if (!\BCC\Trust\Core\Support\PageAccess::viewerMaySeeId($targetId, $attestorUserId)) {
                throw $notFound;
            }
            return;
        }

        $access = MemberTargetAccess::check($attestorUserId, $targetId);
        if ($access === MemberTargetAccess::UNAVAILABLE) {
            throw new AttestationException(
                AttestationException::CODE_UNAVAILABLE,
                MemberTargetAccess::UNAVAILABLE_MESSAGE,
                503
            );
        }
        if ($access !== MemberTargetAccess::OPEN) {
            throw $notFound;
        }
    }

    /**
     * Resolve target owner for self-target detection.
     *   - user_profile → target_id IS the user_id
     *   - *_card       → wp_posts.post_author of the CPT row
     *
     * Returns 0 when the target doesn't exist (caller surfaces 404).
     */
    private static function resolveTargetOwnerUserId(string $targetKind, int $targetId): int
    {
        if ($targetId <= 0) {
            return 0;
        }
        if ($targetKind === 'user_profile') {
            $user = get_userdata($targetId);
            return $user instanceof \WP_User ? (int) $user->ID : 0;
        }
        $post = get_post($targetId);
        if (!($post instanceof \WP_Post) || $post->post_status !== 'publish') {
            return 0;
        }
        return (int) $post->post_author;
    }

    /**
     * Trim + length-cap the context_note. Returns null for empty/whitespace.
     * §J.2 contract: ≤ 280 chars, optional free-text rationale.
     */
    private static function sanitizeContextNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }
        $trim = trim($note);
        if ($trim === '') {
            return null;
        }
        // Strip control chars + sanitize. Use sanitize_textarea_field
        // to preserve newlines (note may be multi-line rationale) while
        // stripping HTML tags / script injection.
        $clean = sanitize_textarea_field($trim);
        if (function_exists('mb_substr')) {
            $clean = mb_substr($clean, 0, self::CONTEXT_NOTE_MAX_LENGTH);
        } else {
            $clean = substr($clean, 0, self::CONTEXT_NOTE_MAX_LENGTH);
        }
        return $clean === '' ? null : $clean;
    }

    // ──────────────────────────────────────────────────────────────────
    // Response builders (private)
    // ──────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed> §J.2 response shape
     */
    private function buildCastResponse(object $row, string $status): array
    {
        $createdAtRaw = isset($row->created_at) ? (string) $row->created_at : '';
        $createdAtIso = self::formatIso($createdAtRaw);
        $reaffirmedAtRaw = isset($row->reaffirmed_at) ? (string) $row->reaffirmed_at : '';
        $weight = isset($row->weight_at_time) ? (float) $row->weight_at_time : self::DEFAULT_WEIGHT;
        $contextNote = isset($row->context_note) && is_string($row->context_note) && $row->context_note !== ''
            ? (string) $row->context_note
            : null;

        $attestorUserId = isset($row->attestor_user_id) ? (int) $row->attestor_user_id : 0;

        return [
            'id'             => isset($row->id) ? (int) $row->id : 0,
            'status'         => $status,
            'kind'           => isset($row->kind) ? (string) $row->kind : '',
            'target_kind'    => isset($row->target_kind) ? (string) $row->target_kind : '',
            'target_id'      => isset($row->target_id) ? (int) $row->target_id : 0,
            'weight_at_time' => $weight,
            'context_note'   => $contextNote,
            'created_at'     => $createdAtIso,
            'reaffirmed_at'  => $reaffirmedAtRaw !== '' ? self::formatIso($reaffirmedAtRaw) : null,
            // Slice E ships real decay synthesis; V1 returns weight_at_time
            // unmodified (decay age = 0 the moment we just inserted).
            'decay' => [
                'current_weight' => $weight,
                'as_of'          => $createdAtIso,
            ],
            'attestor_summary' => $this->buildAttestorSummary($attestorUserId, true),
        ];
    }

    /**
     * @return array<string, mixed> §J.3 response shape
     */
    private function buildRevokeResponse(object $row, int $attestorUserId): array
    {
        $revokedAtRaw = isset($row->revoked_at) ? (string) $row->revoked_at : '';
        return [
            'id'               => isset($row->id) ? (int) $row->id : 0,
            'revoked_at'       => $revokedAtRaw !== '' ? self::formatIso($revokedAtRaw) : null,
            'attestor_summary' => $this->buildAttestorSummary($attestorUserId, true),
        ];
    }

    /**
     * @return array<string, mixed> §J.2.1 response shape
     */
    private function buildReaffirmResponse(object $row): array
    {
        $reaffirmedAtRaw = isset($row->reaffirmed_at) ? (string) $row->reaffirmed_at : '';
        return [
            'id'             => isset($row->id) ? (int) $row->id : 0,
            'reaffirmed_at'  => $reaffirmedAtRaw !== '' ? self::formatIso($reaffirmedAtRaw) : null,
            // Slice E ships decay reset — V1 advertises the new baseline.
            'decay_reset_to' => self::DEFAULT_WEIGHT,
        ];
    }

    /**
     * Build the §J.2 `attestor_summary` view-model. When $selfView is
     * true (cast/revoke/reaffirm responses are always self-views), the
     * payload includes the operator-private fields (graduated slots
     * count + reliability sub-tracks). Per §J.3.2 asymmetric display,
     * those fields are omitted from third-party roster responses.
     *
     * V1 Slice C emits the contract-stable shape with V1 baseline
     * values; Slice E replaces null/zero placeholders with the
     * computed synthesis outputs (operator_reliability, badges,
     * standing classification, dormancy detection).
     *
     * @return array<string, mixed>
     */
    private function buildAttestorSummary(int $attestorUserId, bool $selfView): array
    {
        $tier      = $this->reputationRepo->getTier($attestorUserId);
        $baseline  = self::standBehindBaselineFor($tier);
        $used      = $this->repo->countActiveStandBehindByAttestor($attestorUserId);

        // §J.1 graduated slots — only matters when we have a reliability
        // signal to read. Resolved once from the cache (live-fallback on miss).
        // For third-party rows we still need the EFFECTIVE total (baseline +
        // graduated) since that's the operator's real capacity; only the
        // graduated COUNT itself is self-only.
        $graduated = $this->resolveGraduatedSlots($attestorUserId);

        $summary = [
            'stand_behind_slots_used'  => $used,
            'stand_behind_slots_total' => $baseline + $graduated,
            'is_dormant'               => false,         // V1 baseline; Slice E.
            'reliability_standing'     => 'newly_active', // V1 baseline; Slice E.
            'badges'                   => [],            // V1 baseline; Slice E.
        ];

        if ($selfView) {
            // Self-only fields per §J.3.2 — never exposed to third-party
            // queries. operator_reliability stays null here (the live numeric
            // belongs to /me/reliability, not the cast/revoke summary); the
            // two sub-tracks are filled from the same cache-first source as
            // /me/reliability so the self-view is internally consistent.
            $summary['stand_behind_slots_graduated'] = $graduated;
            $summary['operator_reliability']  = null;

            [$consensusReliability, $earlyReadAccuracy] = $this->resolveReliabilitySubTracks($attestorUserId);
            $summary['consensus_reliability'] = $consensusReliability;
            $summary['early_read_accuracy']   = $earlyReadAccuracy;
        }

        return $summary;
    }

    /**
     * Resolve the operator's two §J.3.2.1 Early Read sub-tracks
     * (consensus_reliability, early_read_accuracy) cache-first with a live
     * classify fallback on miss — the same SELF-ONLY source /me/reliability
     * uses, so the cast/revoke self-view never disagrees with the self-mirror.
     * Read path only — never writes the cache (§5 / Slice 3: cron owns writes).
     *
     * @return array{0: float, 1: float} [consensus_reliability, early_read_accuracy]
     */
    private function resolveReliabilitySubTracks(int $attestorUserId): array
    {
        $cached = $this->reliabilityCacheRepo->getByUserId($attestorUserId);
        if ($cached !== null) {
            return [
                isset($cached->consensus_reliability) ? (float) $cached->consensus_reliability : 0.0,
                isset($cached->early_read_accuracy) ? (float) $cached->early_read_accuracy : 0.0,
            ];
        }

        $classification = $this->outcomeClassifier->classifyForAttestor($attestorUserId);
        return [
            $classification['consensus_reliability'],
            $classification['early_read_accuracy'],
        ];
    }

    /**
     * Convert a MySQL DATETIME string (stored in site-local timezone
     * by `current_time('mysql')`) into ISO 8601 UTC. Returns the input
     * verbatim if parsing fails — the FE renders any non-empty string
     * gracefully and we never want a malformed timestamp to break the
     * envelope.
     */
    private static function formatIso(string $mysqlDatetime): string
    {
        if ($mysqlDatetime === '') {
            return '';
        }
        try {
            $tz = function_exists('wp_timezone')
                ? wp_timezone()
                : new DateTimeZone(date_default_timezone_get() ?: 'UTC');
            $dt = new DateTimeImmutable($mysqlDatetime, $tz);
            return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable $_) {
            return $mysqlDatetime;
        }
    }

    /**
     * Shape a raw attestation row into the locked viewer-attestation
     * slot shape. Returns null when the row is null (no attestation
     * cast for this kind).
     *
     * Only `id` and `created_at` leak per §J.6 — the view-model
     * intentionally omits `weight_at_time`, `attestation_order_in_target`,
     * and other internal fields per §J.4.1 synthesis invisibility.
     *
     * @return array{id: int, created_at: string}|null
     */
    private static function shapeViewerSlot(?object $row): ?array
    {
        if ($row === null) {
            return null;
        }
        if (!isset($row->id, $row->created_at)) {
            return null;
        }
        $id = (int) $row->id;
        $createdAt = (string) $row->created_at;
        if ($id <= 0 || $createdAt === '') {
            return null;
        }
        return [
            'id'         => $id,
            'created_at' => $createdAt,
        ];
    }
}
