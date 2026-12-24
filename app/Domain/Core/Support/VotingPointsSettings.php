<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * How many points a member needs for a downvote or a vote on a dispute. One
 * number for both, changed in wp-admin (VotingPointsPage) without a release.
 *
 * Stored as `{minimum, changed_at, changed_by}` in one autoloaded option, so
 * the page can say who changed it last. A missing or damaged value is the
 * default, never "no minimum".
 */
final class VotingPointsSettings
{
    public const OPTION = 'bcc_voting_points';

    public const DEFAULT_MINIMUM = 3.0;

    /** 0 would switch the rule off; above 15 it would ask more than Trusted does. */
    public const MIN = 1.0;
    public const MAX = 15.0;

    /** A vouch counts once the member who gives it has been here this many days. */
    public const VOUCH_MIN_DAYS = 7;

    public static function minimum(): float
    {
        return self::parse(self::stored()['minimum'] ?? null) ?? self::DEFAULT_MINIMUM;
    }

    /** @return array{at: string, by: int}|null null = never changed */
    public static function lastChange(): ?array
    {
        $stored = self::stored();
        if (self::parse($stored['minimum'] ?? null) === null
            || !is_string($stored['changed_at'] ?? null)
            || !is_numeric($stored['changed_by'] ?? null)
        ) {
            return null;
        }
        return ['at' => $stored['changed_at'], 'by' => (int) $stored['changed_by']];
    }

    /** @return bool False when the database did not take it. */
    public static function save(float $minimum, int $changedBy): bool
    {
        return update_option(self::OPTION, [
            'minimum'    => number_format($minimum, 1, '.', ''),
            'changed_at' => gmdate('Y-m-d H:i:s'),
            'changed_by' => $changedBy,
        ], true);
    }

    /**
     * A number from MIN to MAX with at most one decimal, or null. Nothing is
     * rounded or moved into the range: a typing mistake must not become a rule.
     *
     * @param mixed $value
     */
    public static function parse($value): ?float
    {
        if (!is_string($value) || preg_match('/^\d{1,2}(\.\d)?$/D', trim($value)) !== 1) {
            return null;
        }
        $number = (float) trim($value);

        return $number >= self::MIN && $number <= self::MAX ? $number : null;
    }

    /** @return array<mixed> */
    private static function stored(): array
    {
        $stored = get_option(self::OPTION, []);

        return is_array($stored) ? $stored : [];
    }
}
