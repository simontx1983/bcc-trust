<?php

declare(strict_types=1);

namespace BCC\Trust\Core\DTO;

use BCC\Trust\Core\Support\VotingPointsSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A member's points for downvotes and dispute votes, and the minimum that
 * applied when they were read. Built by {@see \BCC\Trust\Core\Services\VotingPoints}.
 *
 * `points` is the exact number the decision was made on. Everything sent to
 * the member goes through {@see toArray()}, which rounds it DOWN to one
 * decimal: 2.96 is shown as 2.9, never as a 3 that was refused.
 */
final class VotingPointsDTO
{
    /** Stored parts are decimals and the sum is a float. */
    private const TOLERANCE = 1e-9;

    public readonly bool $enough;

    public function __construct(
        public readonly float $points,
        public readonly float $minimum
    ) {
        $this->enough = $points + self::TOLERANCE >= $minimum;
    }

    /** @return array{points: float, minimum: float, vouch_min_days: int} */
    public function toArray(): array
    {
        return [
            'points'         => floor(($this->points + self::TOLERANCE) * 10) / 10,
            'minimum'        => $this->minimum,
            'vouch_min_days' => VotingPointsSettings::VOUCH_MIN_DAYS,
        ];
    }

    /**
     * A permission entry with the numbers beside it. All are null when the
     * points were not read, for example because an earlier rule refused.
     *
     * @param array{allowed: bool, unlock_hint: string|null, reason_code: string|null} $entry
     * @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null, points: float|null, minimum: float|null, vouch_min_days: int|null}
     */
    public static function onEntry(array $entry, ?self $points): array
    {
        return $entry + ($points?->toArray() ?? ['points' => null, 'minimum' => null, 'vouch_min_days' => null]);
    }
}
