<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\AdjudicationClaimRepository;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Disputes\Repositories\DisputeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Disputes from before staff confirmed results: accepted or rejected by the
 * vote alone, but never finished.
 *
 * The adjudication claim is written in the same transaction as the change it
 * stands for, so it tells what really happened:
 *   - no claim              → nothing was changed: staff decide it now;
 *   - claim for this result → it was carried out: mark it finished;
 *   - claim for another one → left alone. DisputeRepository::countNotCarriedOut()
 *     keeps showing it to staff.
 *
 * No new row of this kind can appear, so the set only gets smaller.
 */
final class UnfinishedResultRepair
{
    /** Long enough for a worker of the previous release to be gone. */
    private const MIN_AGE_SECONDS = 15 * MINUTE_IN_SECONDS;

    private const BATCH = 50;

    public static function run(): void
    {
        $before = gmdate('Y-m-d H:i:s', time() - self::MIN_AGE_SECONDS);

        foreach (DisputeRepository::listUnfinishedWithoutDecision($before, self::BATCH) as $disputeId) {
            try {
                $result = self::repair($disputeId, $before);
            } catch (\Throwable $e) {
                // Also a newer open dispute on the same downvote (duplicate
                // key): only one can be open, so the old one stays as it is.
                $result = 'left: ' . $e->getMessage();
            }
            if ($result === 'sent_back') {
                DisputeNotificationService::enqueueStaffWaiting($disputeId);
            }
            DisputeRepository::invalidateDispute($disputeId);
            Logger::info('[bcc-disputes] unfinished_result_checked', [
                'dispute_id' => $disputeId,
                'result'     => $result,
            ]);
        }
    }

    /** Marker and move in one transaction, on a locked row. */
    private static function repair(int $disputeId, string $before): string
    {
        return TransactionManager::run(static function () use ($disputeId, $before): string {
            $status = DisputeRepository::lockUnfinishedWithoutDecision($disputeId, $before);
            if ($status === null) {
                return 'no_longer_open';
            }

            $claimed = (new AdjudicationClaimRepository())->claimedOutcomeForUpdate($disputeId);
            if ($claimed === null) {
                DisputeRepository::sendBackToStaff($disputeId);
                return 'sent_back';
            }
            if ($claimed !== $status) {
                return 'left: carried out with another result';
            }
            if (!DisputeRepository::setAdjudicationStatus($disputeId, 'completed')) {
                throw new \RuntimeException('the status could not be written');
            }
            return 'finished';
        });
    }
}
