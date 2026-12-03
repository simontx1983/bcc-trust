<?php
/**
 * PageClaimVisibility — a `page_claim` feed post is for its claimant, and
 * for nobody else.
 *
 * ## What this closes
 *
 * `page_claim` is an AUTOMATIC post: `ActivityStreamWriter::onPageClaimed()`
 * writes the activity row when `bcc_page_claimed` fires. So the row's own
 * timestamp **is the moment the page was claimed**, and the post's
 * `posted_at` discloses it to anyone the post reaches.
 *
 * ⚠⚠ THE EARLIER FIX WAS NOT ENOUGH, AND THAT IS THE WHOLE POINT. An
 * earlier revision removed the claim's `verified_at` from the post's `body`
 * (api-contract-v1.md §10: *"no longer carries the claim's `verified_at`.
 * The post's own `posted_at` stays."*). Taking a date out of the payload of
 * a post whose EXISTENCE is dated does not hide the date — it only moves it
 * one field across. The post itself has to go.
 *
 * The rule it serves: no public dates of wallet verification, page claim,
 * group-team join, or X/GitHub verification (owner decision 2026-11-24).
 *
 * ## What stays public, deliberately
 *
 * ⭐ THAT A PAGE IS CLAIMED. The card still shows CLAIMED / UNCLAIMED, and
 * the claim CTA still appears on an unclaimed page. The fact is public; the
 * date is not — the same shape as the 2026-12-02 ruling that a self-send
 * shows "Wallet Verified" publicly without showing when. Only the dated
 * feed post goes.
 *
 * ## Nothing is deleted
 *
 * A READ-TIME drop, like {@see \BCC\Trust\Core\Services\Feed\FeedHydrationPipeline}'s
 * F-89 drop of an unverified claim and F-88's of a removed review. The rows
 * stay, so the claimant keeps seeing their own post and a change of rule
 * needs no backfill.
 *
 * ## ⚠⚠ WHY THIS IS A SHARED PREDICATE AND NOT TWO `if`s
 *
 * The permalink has two entry points that MUST agree:
 * `FeedRankingService::getActivityById()` (render it) and
 * `canView()` (may this member be told about it?, used by
 * `NotificationDispatcher::dispatchMentionsFor()` for the mention bell).
 * `visibleActivity()` is their shared core precisely "so the two cannot
 * disagree".
 *
 * Had this drop gone only into hydration, `canView()` would answer **yes**
 * for a post `getActivityById()` then refuses — a mention bell linking to a
 * 404. So the permalink applies this at the GATE, where both entry points
 * get it structurally, and the feed lists apply the same predicate in
 * hydration. One rule, two call sites, no second copy of the decision.
 *
 * ⚠ Note for whoever reads `canView()`'s docblock: its claim that
 * "hydration only decorates and never drops an item" was ALREADY untrue
 * before this change — F-89 drops an unverified claim there. That docblock
 * is corrected in this change; the F-89 divergence itself is pre-existing
 * and is left alone rather than quietly rewritten here.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class PageClaimVisibility
{
    /** The one kind this hides. */
    public const KIND = 'page_claim';

    /**
     * Must this item be withheld from this viewer?
     *
     * True only for a `page_claim` post read by someone other than its own
     * author. Every other kind, and the claimant's own view, answer false.
     *
     * ⚠ ANONYMOUS IS NOT THE CLAIMANT. `$viewerId <= 0` can never match an
     * author id, so a signed-out reader is withheld — which is the case
     * this exists for, and the one the shared `/feed/hot` payload is built
     * under.
     *
     * ⚠ A MISSING OR MALFORMED AUTHOR BLOCK IS WITHHELD, NOT SHOWN. An item
     * whose author cannot be read is not demonstrably the viewer's own, and
     * on a dated post the safe default is to withhold. (The feed's other
     * author-reading paths default the other way, because there the cost of
     * being wrong is a missing badge rather than a disclosed date.)
     *
     * @param array<string, mixed> $item a feed item, hydrated or not — this
     *        reads only `post_kind` and `author.id`, both of which bcc-core's
     *        normaliser sets before hydration
     */
    public static function hiddenFrom(array $item, int $viewerId): bool
    {
        $kind = is_string($item['post_kind'] ?? null) ? $item['post_kind'] : '';
        if ($kind !== self::KIND) {
            return false;
        }

        if ($viewerId <= 0) {
            return true;
        }

        $author = is_array($item['author'] ?? null) ? $item['author'] : [];
        $raw    = $author['id'] ?? null;

        // ⚠ int OR a numeric string. The feed's other author readers use a
        // strict `is_int()` because bcc-core's normaliser emits ints, and on
        // those paths a wrong type costs a missing badge. Here it would cost
        // the CLAIMANT their own post, so a `"42"` that genuinely is the
        // viewer is accepted. Anything else — null, a non-numeric string, an
        // array — stays 0 and is withheld, which is still the safe
        // direction.
        $authorId = is_int($raw) ? $raw : (is_string($raw) && ctype_digit($raw) ? (int) $raw : 0);

        return $authorId !== $viewerId;
    }
}
