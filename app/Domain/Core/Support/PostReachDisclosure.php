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
 * ({@see \BCC\Trust\Core\Services\PostAnalyticsService}) are unaffected and
 * still show every figure from the first view, including the per-source
 * breakdown this class never publishes.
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
}
