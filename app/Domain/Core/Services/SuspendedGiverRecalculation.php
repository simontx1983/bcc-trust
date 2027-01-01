<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\AttestationRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Scores everybody again whom a member vouched for or backed, after that
 * member was suspended or banned, or let back in.
 *
 * While a member is suspended their vouches and backs don't count, neither
 * for the score nor for Elite. The repository leaves them out; this only makes
 * the stored scores follow at once.
 *
 * Runs as a job, never in the request of the staff member. At most
 * BCC_ATTEST_GIVER_JOB_MAX_TARGETS targets a run: the nightly run
 * ({@see AttestationScoreSynthesis::runDecaySweep()}) does every target
 * anyway, so what is left over or fails here follows then.
 */
final class SuspendedGiverRecalculation
{
    public const JOB = 'bcc_trust_async_suspension_fanout';

    public function __construct(
        private readonly AttestationRepository $attestations,
        private readonly AttestationScoreSynthesis $synthesis,
        private readonly EliteEligibilityService $elite,
        private readonly MemberSelfPageService $selfPages
    ) {
    }

    /**
     * Listens to `bcc_user_suspension_changed`, which a suspension by BCC and
     * a PeepSo ban both send, at the start and at the end. Two changes before
     * the job has run need one run: it reads how things stand then.
     */
    public static function schedule(int $userId): void
    {
        if ($userId > 0 && !wp_next_scheduled(self::JOB, [$userId])) {
            wp_schedule_single_event(time(), self::JOB, [$userId]);
        }
    }

    /** @return array{done: int, failed: int, left: int} targets */
    public function run(int $giverId): array
    {
        $targets = [];
        foreach ($this->attestations->listActiveByAttestor($giverId) as $row) {
            $targets[$row->target_kind . ':' . $row->target_id] = [$row->target_kind, $row->target_id];
        }

        $result = ['done' => 0, 'failed' => 0, 'left' => max(0, count($targets) - BCC_ATTEST_GIVER_JOB_MAX_TARGETS)];
        foreach (array_slice($targets, 0, BCC_ATTEST_GIVER_JOB_MAX_TARGETS) as [$kind, $id]) {
            try {
                // Elite first, as after a vouch: the synthesis writes the tier with it.
                $this->elite->recomputeFor($kind === 'user_profile' ? $this->selfPages->ensureSelfPage($id) : $id);
                $this->synthesis->recomputeFor($kind, $id);
                $result['done']++;
            } catch (\Throwable $e) {
                $result['failed']++;
                Logger::error('[bcc-trust] recalculation after a suspension failed', [
                    'target_kind' => $kind,
                    'target_id'   => $id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }
}
