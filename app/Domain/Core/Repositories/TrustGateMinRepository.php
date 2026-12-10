<?php
/**
 * TrustGateMinRepository — the ONE reader of a plain group's trust-score
 * minimum (`_bcc_trust_gate_min`), through bcc-core's PostMetaRepository
 * (ProbesReads, never get_post_meta()), for every surface that shows or
 * enforces it (F-463, F-477).
 *
 * The rule, the same on every surface so the card, the group page and the
 * join door can never disagree:
 *   - no row (or only empty rows) is 0: no minimum, a real answer;
 *   - duplicate rows: the HIGHEST counts;
 *   - a non-empty value that is not a number is UNKNOWN, never 0;
 *   - a read that cannot be trusted is UNKNOWN for every group asked.
 *
 * UNKNOWN fails closed at the caller: the join door refuses (503), the
 * join verdict on a card or the group page answers `unavailable`, and the
 * wire `trust_min` is null (a minimum is never invented, and never shown
 * as "none" with a Join button beside it).
 *
 * Bounded by core: PostMetaRepository::BATCH_MAX ids per call, so a larger
 * list is read in chunks rather than refused.
 *
 * @package BCC\Trust\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Repositories\PostMetaRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class TrustGateMinRepository
{
    public const META_KEY = '_bcc_trust_gate_min';

    /**
     * The minimum per group id: 0 for no minimum, null when THAT group's
     * stored value is unusable; null for the whole call when the read
     * cannot be trusted.
     *
     * @param  list<int> $groupIds
     * @return array<int, int|null>|null
     */
    public static function forGroups(array $groupIds): ?array
    {
        $ids = [];
        foreach ($groupIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk(array_values($ids), PostMetaRepository::BATCH_MAX) as $chunk) {
            $rows = PostMetaRepository::valuesOrUnknown($chunk, [self::META_KEY]);
            if ($rows === null) {
                return null;
            }
            foreach ($chunk as $id) {
                $out[$id] = self::fold($rows[$id][self::META_KEY] ?? []);
            }
        }

        return $out;
    }

    /** One group's minimum: 0 for none, null when it cannot be known. */
    public static function forGroup(int $groupId): ?int
    {
        if ($groupId <= 0) {
            return 0;
        }
        $map = self::forGroups([$groupId]);

        return $map === null ? null : ($map[$groupId] ?? null);
    }

    /**
     * The stored rows of one group folded to its minimum.
     *
     * @param list<string> $values lowest meta_id first (core's order)
     */
    private static function fold(array $values): ?int
    {
        $min = 0;
        foreach ($values as $value) {
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            if (!is_numeric($value)) {
                return null;
            }
            $min = max($min, (int) $value);
        }

        return $min;
    }
}
