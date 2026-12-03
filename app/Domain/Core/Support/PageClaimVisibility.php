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
     * The activity module id that carries {@see self::KIND}.
     *
     * ⚠⚠ A LOCAL WIRE CONSTANT, DELIBERATELY, and this is the one
     * duplication in the design. {@see self::hiddenFromRow()} is called from
     * `CommentService` and `MemberProfileComposer`, paths that a dozen unit
     * suites exercise with their own cut-down `FeedItemNormalizer` doubles —
     * several declare `publicFeedModuleIds()` and nothing else. Reading
     * bcc-core's `MODULE_TO_KIND` here made 14 of those tests fail on an
     * undefined constant, for a reason that had nothing to do with what they
     * test.
     *
     * The same trade-off {@see NoReactionsGate} makes, and for the same
     * reason: a repeated wire value whose agreement is ASSERTED beats a
     * compile-time dependency reaching into every caller's test doubles.
     * `LiveShiftClaimPrivacyTest::testTheModuleIdsAreTheOnesCoreAssigns()`
     * reads bcc-core's real map and fails if 201 ever means something other
     * than `page_claim`, so the duplication cannot drift silently. That test
     * lives there because it is the one file in this rule's set that loads
     * the real `FeedItemNormalizer` rather than a suite double — which is
     * the whole reason this constant exists.
     *
     * ⚠ The POLICY is not duplicated. Which kind is withheld, and from whom,
     * lives only here; this constant is the wire value that names the kind
     * on a raw row, nothing more. The feed paths never use it — they read
     * the `post_kind` bcc-core already resolved.
     */
    public const MODULE_ID = '201';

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

    /**
     * The same question, asked of a RAW `peepso_activities` row.
     *
     * ⭐ ONE CONVERSION, for every caller that reads activity rows without
     * going through the feed hydration pipeline — the profile's `live_shift`
     * and the comments listing today. Those callers each have a row, not a
     * FeedItem, and writing the conversion at each of them is how the two
     * drift: one would read `act_user_id`, the next would forget it and
     * compare against a user id it happened to have in scope.
     *
     * ⚠ The module is matched against {@see self::MODULE_ID}, a local wire
     * constant whose agreement with bcc-core's map is asserted by a test —
     * see that constant for why it is not read from the map directly. Any
     * other module is not withheld, which is right: this rule is about one
     * kind.
     *
     * ⚠ Compared as a STRING. The column is a SMALLINT and wpdb hands it
     * back as a numeric string, but a caller may well have an int, so both
     * are normalised rather than trusted.
     *
     * @param object $row a row as `PeepSoActivityRepository` returns it
     */
    public static function hiddenFromRow(object $row, int $viewerId): bool
    {
        $module = isset($row->act_module_id) ? (string) $row->act_module_id : '';
        if ($module !== self::MODULE_ID) {
            return false;
        }

        return self::hiddenFrom(
            [
                'post_kind' => self::KIND,
                'author'    => ['id' => (int) ($row->act_user_id ?? 0)],
            ],
            $viewerId
        );
    }
}
