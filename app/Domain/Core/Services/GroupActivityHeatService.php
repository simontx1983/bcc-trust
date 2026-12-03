<?php
/**
 * GroupActivityHeatService — turns raw post counts into the API
 * `activity` block (heat / posts_last_7d / last_activity_at).
 *
 * The frontend's "ghost-town protection" surface: users see heat at a
 * glance and avoid sleepy rooms. Bucketing is server-authoritative so
 * thresholds can be re-tuned (via the `bcc_group_heat_thresholds`
 * filter) without a frontend release.
 *
 * Default thresholds:
 *   cold:  0–2 posts in the last 7 days
 *   warm:  3–9 posts
 *   hot:   10+ posts
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Repositories\PeepSoGroupRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class GroupActivityHeatService {

    public const HEAT_COLD = 'cold';
    public const HEAT_WARM = 'warm';
    public const HEAT_HOT  = 'hot';

    /**
     * Batch fetch the activity block for a set of groups.
     *
     * Groups with no recent activity get a zero-count block with
     * `heat = cold` and `last_activity_at = null` — the field always
     * exists in the response for shape consistency.
     *
     * `heat_label` is the server-authoritative display string for the
     * heat bucket. The frontend renders it verbatim per §A2 / §S — no
     * client-side `heat === "hot" ? "Hot" : ...` mapping.
     *
     * The counts exclude moderated posts: a post moderation has hidden
     * stays `publish`, so the hidden set (HiddenActivityRepository::
     * getAllHiddenIds(), cached) is left out of the posts, the active
     * posters and the last activity alike.
     *
     * ⚠ When EITHER read fails — the hidden set (no last-known-good list
     * exists) or the activity read itself — every group gets an UNKNOWN block:
     * posts_last_7d, active_members_7d, heat, heat_label and last_activity_at
     * are all null. A guessed number (an unfiltered count, or 0) is never
     * shown, and neither is a guessed `heat: cold`.
     *
     * @param int[] $groupIds
     * @return array<int, array{
     *     posts_last_7d: int|null,
     *     active_members_7d: int|null,
     *     last_activity_at: string|null,
     *     heat: string|null,
     *     heat_label: string|null
     * }>
     */
    public function forGroups(array $groupIds): array {
        if ($groupIds === []) {
            return [];
        }

        $hidden = self::hiddenActIds();
        if ($hidden === null) {
            return self::unknownBlocks($groupIds);
        }

        $raw = PeepSoGroupRepository::getActivityHeat($groupIds, 7 * DAY_IN_SECONDS, $hidden);
        if ($raw === null) {
            // Logged for the same reason as the branch above (nothing below
            // this records the failure) and at the same volume: hiddenActIds()
            // already logs per request on THIS surface when its own read
            // fails, so the twin cause adds no new volume class. Throttling
            // only one of the two would make one outage look different from
            // the other depending on which read broke, which is the opposite
            // of what an operator needs here.
            \BCC\Core\Log\Logger::error(
                '[GroupActivityHeatService] the activity read could not be trusted; no counts shown',
                ['groups' => count($groupIds)]
            );
            return self::unknownBlocks($groupIds);
        }

        [$warmAt, $hotAt] = $this->thresholds();

        $out = [];
        foreach ($groupIds as $groupId) {
            $row = $raw[$groupId] ?? null;
            $posts = $row !== null ? (int) $row->posts : 0;
            // Distinct posters in the same window — rides on the heat
            // query, so it costs nothing extra to carry.
            $actives = $row !== null ? (int) $row->actives : 0;
            $lastAt = $row !== null && $row->last_at !== null
                ? $this->toIso8601((string) $row->last_at)
                : null;
            $heat = $this->bucket($posts, $warmAt, $hotAt);

            $out[$groupId] = [
                'posts_last_7d'     => $posts,
                'active_members_7d' => $actives,
                'last_activity_at'  => $lastAt,
                'heat'              => $heat,
                'heat_label'        => $this->heatLabel($heat),
            ];
        }
        return $out;
    }

    /**
     * The UNKNOWN activity block for every group: all five fields null.
     *
     * ⚠⚠ NOTHING AUTOMATED CATCHES THE BUG THIS CLOSES, so it is written
     * down here. PHPStan L8 reported no error at all for the null activity
     * read, because `$raw[$groupId] ?? null` is a valid offset access on
     * null: every group simply fell to the `$row === null` arm and was
     * served `posts_last_7d: 0`, `active_members_7d: 0`, `heat: cold`,
     * `heat_label: "Quiet"`. That is a guessed number presented as a fact
     * about the room, and it is the exact thing the contract above promises
     * never to show — a busy community would have been labelled Quiet on
     * every card for as long as the read stayed broken.
     *
     * The literal lives in one place so the two unreadable-read branches
     * cannot drift into disagreeing about what "unknown" looks like.
     *
     * @param int[] $groupIds
     * @return array<int, array{
     *     posts_last_7d: null,
     *     active_members_7d: null,
     *     last_activity_at: null,
     *     heat: null,
     *     heat_label: null
     * }>
     */
    private static function unknownBlocks(array $groupIds): array {
        return array_fill_keys($groupIds, [
            'posts_last_7d'     => null,
            'active_members_7d' => null,
            'last_activity_at'  => null,
            'heat'              => null,
            'heat_label'        => null,
        ]);
    }

    /**
     * The act ids moderation has hidden, which every activity count leaves
     * out; null when they cannot be read (getAllHiddenIds() then has no
     * last-known-good list to serve either). Logged.
     *
     * Public so the rank stewardship sweep counts its active posters the
     * same way.
     *
     * @return list<int>|null
     */
    public static function hiddenActIds(): ?array {
        try {
            return \BCC\Trust\Core\Plugin::instance()->hiddenActivityRepository()->getAllHiddenIds();
        } catch (\BCC\Trust\Core\Exceptions\RepositoryException $e) {
            \BCC\Core\Log\Logger::error('[GroupActivityHeatService] moderated posts could not be read; activity counts left out', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Server-authoritative display string for a heat bucket. Filterable
     * via `bcc_group_heat_label` so the copy can be re-tuned without a
     * frontend release. Defaults match the in-tree Floor design vocab —
     * "Quiet" reads less judgmental than "Cold" while still steering
     * users to active rooms.
     */
    private function heatLabel(string $heat): string {
        $defaults = [
            self::HEAT_HOT  => 'Hot',
            self::HEAT_WARM => 'Warm',
            self::HEAT_COLD => 'Quiet',
        ];
        $label = $defaults[$heat] ?? 'Quiet';

        /** @var string $filtered */
        $filtered = apply_filters('bcc_group_heat_label', $label, $heat);
        return (string) $filtered;
    }

    private function toIso8601(string $mysqlGmt): ?string {
        // Guard against MySQL zero-dates and any non-parseable input.
        // Returning null > fabricating "now" via fallback — a corrupted
        // timestamp must not surface as "active just now" to the user.
        if ($mysqlGmt === '' || $mysqlGmt === '0000-00-00 00:00:00') {
            return null;
        }
        $ts = strtotime($mysqlGmt . ' UTC');
        if ($ts === false) {
            return null;
        }
        return gmdate('c', $ts);
    }

    /**
     * @return array{0: int, 1: int} [warm_at, hot_at]
     */
    private function thresholds(): array {
        /** @var array{0?: int, 1?: int}|array<string, int> $raw */
        $raw = apply_filters('bcc_group_heat_thresholds', ['warm' => 3, 'hot' => 10]);

        $warmAt = isset($raw['warm']) ? (int) $raw['warm'] : (int) ($raw[0] ?? 3);
        $hotAt  = isset($raw['hot'])  ? (int) $raw['hot']  : (int) ($raw[1] ?? 10);

        if ($warmAt < 1) { $warmAt = 1; }
        if ($hotAt <= $warmAt) { $hotAt = $warmAt + 1; }

        return [$warmAt, $hotAt];
    }

    private function bucket(int $posts, int $warmAt, int $hotAt): string {
        if ($posts >= $hotAt)  { return self::HEAT_HOT; }
        if ($posts >= $warmAt) { return self::HEAT_WARM; }
        return self::HEAT_COLD;
    }
}
