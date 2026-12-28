<?php
/**
 * The way down of a member's fraud score.
 *
 * Once a day, a member whose full check gives fewer points today than their
 * stored score loses BCC_TRUST_FRAUD_DECAY_POINTS_PER_DAY. The score never
 * falls below what today's check gives, so it stops where a reason still
 * stands and reaches 0 once none is left. From BCC_TRUST_FRAUD_HIGH on, only staff can lower a score.
 *
 * Everything unclear leaves the score as it is: a failed read, a score that
 * changed since it was read, a day that could not be recorded, a member who
 * is suspended or banned.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Security\FraudDetector;

if (!defined('ABSPATH')) {
    exit;
}

final class FraudScoreDecay
{
    /**
     * `day` is the last day (UTC) this ran, `after` the last member of a run
     * that ended before everybody was done, else 0. The next day goes on
     * there. So a member can miss a day, but never comes down twice in one.
     *
     * Both are saved BEFORE a member's turn: a run that dies keeps its place,
     * and a member it dies on doesn't hold up the ones behind.
     */
    public const OPTION = 'bcc_trust_fraud_decay';

    private const BATCH       = 200;
    private const MAX_BATCHES = 50;
    private const MAX_SECONDS = 60;

    public function __construct(private UserInfoRepository $userInfo)
    {
    }

    /** @return int how many scores came down */
    public function runDaily(): int
    {
        $today = gmdate('Y-m-d');
        $state = get_option(self::OPTION, []);
        $state = is_array($state) ? $state : [];
        if (($state['day'] ?? '') === $today) {
            return 0;
        }

        // The day is taken BEFORE the first score moves: a run that dies
        // half way is not repeated on the same day.
        $after = (int) ($state['after'] ?? 0);
        if (!update_option(self::OPTION, ['day' => $today, 'after' => $after], false)) {
            Logger::error('[bcc-trust] fraud decay skipped: the day could not be recorded', []);
            return 0;
        }

        $deadline = time() + self::MAX_SECONDS;
        $lowered  = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            try {
                $scores = $this->userInfo->getDecayCandidates($after, self::BATCH);
            } catch (\Throwable $e) {
                Logger::error('[bcc-trust] fraud decay stopped: the members could not be read', [
                    'error' => $e->getMessage(),
                ]);
                break;
            }

            // Suspended by us or banned in PeepSo; null = could not be read.
            $suspended = $this->userInfo->suspendedAmongOrUnknown(array_keys($scores));
            if ($suspended === null) {
                Logger::error('[bcc-trust] fraud decay stopped: the suspended members could not be read', []);
                break;
            }
            $suspended = array_flip($suspended);

            foreach ($scores as $userId => $score) {
                if (time() >= $deadline) {
                    break 2;
                }
                $after = $userId;
                if (isset($suspended[$userId])) {
                    continue;
                }
                update_option(self::OPTION, ['day' => $today, 'after' => $after], false);
                $lowered += $this->lowerIfTheReasonIsGone($userId, $score) ? 1 : 0;
            }

            if (count($scores) < self::BATCH) {
                $after = 0;
                break;
            }
        }

        update_option(self::OPTION, ['day' => $today, 'after' => $after], false);

        return $lowered;
    }

    private function lowerIfTheReasonIsGone(int $userId, int $score): bool
    {
        try {
            FraudDetector::clearCache($userId);
            $today    = (int) FraudDetector::analyzeFraud($userId)['score'];
            $newScore = max($today, $score - BCC_TRUST_FRAUD_DECAY_POINTS_PER_DAY);
            if (!$this->userInfo->lowerFraudScore($userId, $score, $newScore)) {
                return false;
            }
            FraudDetector::clearCache($userId);

            // Only a score above MEDIUM weighs on earlier reviews and vouches
            // (FraudDiscountCalculator::retroactiveFactor()).
            if ($score > BCC_TRUST_FRAUD_MEDIUM) {
                $this->userInfo->markVotedPagesForRecalculation($userId);
                $this->userInfo->markEndorsedPagesForRecalculation($userId);
            }

            return true;
        } catch (\Throwable $e) {
            Logger::error('[bcc-trust] fraud decay failed for a member; the score stays', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }
    }
}
