<?php
/**
 * PostReachDisclosure — when a post's view count may be shown in public.
 *
 * ## The rule, and why there is a floor at all
 *
 * A post's view count is published only once it reaches
 * {@see self::MIN_PUBLIC_VIEWS}. Below that the figure is withheld — not
 * zeroed, not rounded, withheld.
 *
 * Owner decision, 2026-12-03: "only from 10+ views". Two reasons point the
 * same way:
 *
 *   1. **Small numbers are personal.** "3 views" on a member's post is a
 *      statement about how few people read them, published under their
 *      name, on a surface they cannot opt out of. A floor is the standard
 *      answer to that, and it costs nothing: the number is cosmetic.
 *   2. **A small number is also the least reliable one.** Views are
 *      de-duplicated per reader per post per 30 minutes, so at single
 *      digits a count is mostly a statement about one or two people's
 *      refresh habits. The contract already says these figures are
 *      indicative rather than audited; the floor keeps the published ones
 *      on the side of that claim where it is defensible.
 *
 * ## ⭐ WITHHELD MEANS THE KEY IS ABSENT, AND IT IS DELIBERATELY AMBIGUOUS
 *
 * The emitter removes `view_count` entirely rather than sending `0` or
 * `null`. That single answer covers THREE different situations:
 *
 *   - the post is below the floor;
 *   - the reach read did not run (the repository answers `null`, never a
 *     zero-filled map);
 *   - the viewer may not see engagement signal on that post at all (a
 *     non-member of the group it was posted in).
 *
 * ⚠⚠ THE CONFLATION IS THE POINT, not a shortcut. Distinguishing "below
 * the floor" from "unknown" would publish the very fact the floor exists to
 * withhold: a `null` that meant "under ten" tells a reader the post has
 * between one and nine views. The client renders nothing in all three
 * cases, so one answer is also the only one it needs.
 *
 * ⚠ This is the opposite choice from
 * {@see \BCC\Trust\Core\Support\ScoreState}, which went out of its way to
 * add a third state so a failed read could not masquerade as a fact. The
 * difference is which way the ambiguity leans. There, collapsing "could not
 * tell" into "no signals" would have PUBLISHED something untrue. Here,
 * separating the cases is what would publish something — so the fewer
 * states the better. A reader of both should see two answers to one
 * question only if they stop at the shape.
 *
 * ## Not a privacy control
 *
 * ⚠ The floor is a disclosure floor, not an access gate. It does not decide
 * who may READ a post, and nothing in trust, ranking, eligibility or
 * moderation reads a view count. The author's own analytics
 * ({@see \BCC\Trust\Core\Services\PostAnalyticsService}) keep their totals
 * exact from the first view; the per-source breakdown, which no public
 * surface ever gets, has its own floor below.
 *
 * ## The author's per-source floor (F-324, owner decision 2026-12-08)
 *
 * In the author's own stats, each figure of a source row (views, daily
 * unique viewers, profile visits) is shown from
 * {@see self::MIN_OWNER_SOURCE_FIGURE}; below that the row says "<5" for
 * it. The totals are not floored. A small figure on a narrow source ("2
 * from a group") says more about who read the post than about the post.
 *
 * ⚠ The opposite answer from the public floor's, on purpose. Here the
 * author is TOLD the figure is below the floor: it is `null` AND named in
 * the row's `below_floor` list, so the panel prints "<5". A `null` that is
 * not listed keeps meaning "could not be read". The public floor withholds
 * without saying so, because there the fact of being under ten is itself
 * what it withholds.
 *
 * ⚠ The rows' ORDER is part of the rule (ownerBySource): exact rows by
 * views, then floored rows by source name, so the order never ranks two
 * hidden figures against each other.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class PostReachDisclosure
{
    /**
     * The floor. A post with fewer views than this publishes none.
     *
     * ⚠ Ten is an owner decision, not a derived constant — if it moves, it
     * moves here and in contract §3's FeedItem section together, and
     * nowhere else: this class is the only place the comparison is made.
     */
    public const MIN_PUBLIC_VIEWS = 10;

    /**
     * The author's per-source floor: a source figure below this reads "<5".
     *
     * ⚠ Five is an owner decision (2026-12-08). It moves here and in the
     * contract's `GET /me/posts/:id/analytics` section together.
     */
    public const MIN_OWNER_SOURCE_FIGURE = 5;

    /**
     * The count a public surface may show, or null for "show nothing".
     *
     * ⚠ `null` IN, `null` OUT. A caller that could not read the figure
     * passes null and gets null, so an unreadable read and a quiet post
     * leave the same trace. See the class docblock: that is deliberate.
     *
     * ⚠ A negative stored value (which no writer in this codebase can
     * produce) is withheld rather than published or clamped to 0 — a count
     * that cannot be true is not a count.
     */
    public static function publicCount(?int $views): ?int
    {
        if ($views === null || $views < self::MIN_PUBLIC_VIEWS) {
            return null;
        }

        return $views;
    }

    /**
     * The author's per-source breakdown with the owner floor applied, in
     * display order.
     *
     * Each figure under {@see self::MIN_OWNER_SOURCE_FIGURE} (0 and any
     * value that cannot be true included) becomes `null` and is named in
     * the row's `below_floor`, which is always present (`[]` when nothing
     * is floored) and lists the figures in a fixed order.
     *
     * Order: rows whose views are shown, most views first; then rows whose
     * views are floored. Ties and the floored rows go by source name, never
     * by the hidden figure: sorting two "<5" rows by their real views
     * would tell the author which is larger.
     *
     * @param array<string, array{views: int, daily_unique_viewers: int, profile_visits: int}> $bySource
     * @return array<string, array{views: int|null, daily_unique_viewers: int|null, profile_visits: int|null, below_floor: list<string>}>
     */
    public static function ownerBySource(array $bySource): array
    {
        $floor = static fn (int $value): ?int => $value >= self::MIN_OWNER_SOURCE_FIGURE ? $value : null;

        $rows = [];
        foreach ($bySource as $source => $figures) {
            $shown = [
                'views'                => $floor($figures['views']),
                'daily_unique_viewers' => $floor($figures['daily_unique_viewers']),
                'profile_visits'       => $floor($figures['profile_visits']),
            ];
            // The floored figures, in the row's own key order.
            $shown['below_floor'] = array_keys(array_filter($shown, static fn (?int $v): bool => $v === null));
            $rows[(string) $source] = $shown;
        }

        uksort($rows, static function (string $a, string $b) use ($rows): int {
            $va = $rows[$a]['views'];
            $vb = $rows[$b]['views'];
            if ($va !== null && $vb !== null && $va !== $vb) {
                return $vb <=> $va; // shown rows: most views first
            }
            if (($va === null) !== ($vb === null)) {
                return $va === null ? 1 : -1; // floored rows after shown ones
            }
            return strcmp($a, $b); // ties, and floored rows among themselves
        });

        return $rows;
    }
}
