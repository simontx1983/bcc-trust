<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\DTO\VotingPointsDTO;
use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Support\VotingPointsSettings;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Has a member earned enough points on BCC to downvote, or to vote on a
 * dispute? The one place both ask.
 *
 * Read from the member's own score row (their self-page, category 0). What
 * counts is {@see TrustScoreService::earnedPoints()}, how many are needed
 * {@see VotingPointsSettings}. A member without a score row has 0 points.
 *
 * A vouch or backing counts only when the member who gave it joined at least
 * {@see VotingPointsSettings::VOUCH_MIN_DAYS} days ago. The stored score
 * doesn't change; only this answer leaves the others out.
 *
 * A read that did not run THROWS. Callers answer "try again" and write
 * nothing: it must never look like 0 points, and never like enough.
 */
final class VotingPoints
{
    public function __construct(
        private readonly ScoreRepository $scores,
        private readonly AttestationScoreSynthesis $vouches
    ) {
    }

    /** @throws RepositoryReadFailure */
    public function forMember(int $userId): VotingPointsDTO
    {
        try {
            $score = $this->scores->getByPageIdOrFail(MemberSelfPageService::selfPageId($userId), 0);
        } catch (\InvalidArgumentException $e) {
            // PageScore refuses a row whose total doesn't match its parts.
            // Until it is recalculated that row can't be read either.
            Logger::error('[bcc-trust] voting_points_row_not_valid', ['user_id' => $userId, 'error' => $e->getMessage()]);
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the stored score row is not valid');
        }

        $vouched = $score === null ? [] : $this->countingBonuses([$userId => $score->getAttestationBonus()]);

        return new VotingPointsDTO(
            $score === null ? 0.0 : TrustScoreService::earnedPoints(
                $score->getPositiveScore(),
                $score->getNegativeScore(),
                $vouched[$userId],
                $score->getPenaltyAdjustment(),
                $score->getContributionBonus()
            ),
            VotingPointsSettings::minimum()
        );
    }

    /**
     * The same for several members, with the same few queries for any number.
     *
     * @param list<int> $userIds
     * @return array<int, VotingPointsDTO> every requested member, by user id
     * @throws RepositoryReadFailure
     */
    public function forMembers(array $userIds): array
    {
        $rows    = $this->scores->earnedPartsOrFail(array_map(MemberSelfPageService::selfPageId(...), $userIds));
        $minimum = VotingPointsSettings::minimum();

        $stored = [];
        foreach ($userIds as $userId) {
            $stored[$userId] = (float) ($rows[MemberSelfPageService::selfPageId($userId)]->attestation_bonus ?? 0.0);
        }
        $vouched = $this->countingBonuses($stored);

        $points = [];
        foreach ($userIds as $userId) {
            $row = $rows[MemberSelfPageService::selfPageId($userId)] ?? null;

            $points[$userId] = new VotingPointsDTO(
                $row === null ? 0.0 : TrustScoreService::earnedPoints(
                    (float) $row->positive_score,
                    (float) $row->negative_score,
                    $vouched[$userId],
                    (float) $row->penalty_adjustment,
                    (float) $row->contribution_bonus
                ),
                $minimum
            );
        }

        return $points;
    }

    /**
     * The stored vouch points, less what comes from givers who are too new.
     * Never more than what is stored: the score is the upper limit.
     *
     * @param array<int, float> $stored attestation_bonus by member id
     * @return array<int, float> the same members
     * @throws RepositoryReadFailure
     */
    private function countingBonuses(array $stored): array
    {
        $withVouches = array_keys(array_filter($stored, static fn (float $bonus): bool => $bonus > 0.0));
        if ($withVouches === []) {
            return $stored;
        }

        $without = $this->vouches->bonusesWithoutNewGivers($withVouches, VotingPointsSettings::VOUCH_MIN_DAYS);
        foreach ($without as $userId => $bonus) {
            $stored[$userId] = min($stored[$userId], $bonus);
        }
        return $stored;
    }
}
