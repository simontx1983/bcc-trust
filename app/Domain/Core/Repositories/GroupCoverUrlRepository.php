<?php
/**
 * GroupCoverUrlRepository — a community group's cover image, batched, on an
 * origin WordPress actually serves.
 *
 * ⭐ ONE batched read for every producer of a community Card. There are two
 * today (`GroupsDiscoveryEndpoint` for the list, `GroupsService::getGroup`
 * for the detail) and `HallsService` becomes a third, so the null-vs-absent
 * rule below lives here rather than three times over.
 *
 * ── WHY THIS IS NOT `PeepSoGroup::get_cover_url()` ──────────────────────
 *
 * ⚠⚠ That accessor starts from `get_cover_default()` and overwrites it only
 * when this same meta is non-empty (peepso-groups `group.php:725-735`), so
 * it can **never report "no cover"**: every group would receive PeepSo's
 * default image and no caller could tell a real cover from a placeholder.
 * This meta is the only signal that separates them — and it is what the
 * accessor itself reads.
 *
 * ⚠ The page AVATAR accessor beside it is worse still: it ends in
 * `_make_user_dir()`, which `@mkdir()`s on a READ. That was trust #884.
 *
 * ── WHY THE STORED VALUE IS REBASED ────────────────────────────────────
 *
 * ⚠⚠ `group_cover_photo` holds a FULL URL, built at UPLOAD TIME:
 * peepso-groups writes `$group->get_image_url() . $hash . '-cover.jpg'`
 * (`groupajax.php:867`, `group.php:834`), and `get_image_url()` is
 * `PeepSo::get_peepso_uri() . 'groups/' . $id . '/'`, which resolves to
 * `content_url() . '/' . …` (`peepso.php:5451`). That is the SAME
 * construction `page_cover_photo` uses, so it carries the SAME problem: a
 * row written before the headless cutover holds a host that may not serve
 * `/wp-content` at all.
 *
 * ⇒ So the value goes through {@see PageCoverUrl::onContentOrigin()}, the
 * rule that already owns this for page covers and for page discovery.
 * ⚠ NOT a new copy of it: pages had this bug, discovery's `cover_url` had
 * it, and emitting the stored value raw here would have been the third
 * instance. The group cover inherits that rule's refusals for free,
 * including its dot-segment check.
 *
 * ⚠ `PageCoverUrl`'s name is narrower than its contents: only `forPage()`
 * is page-specific, while `onContentOrigin()` is the generic rule and is
 * public precisely so a caller holding a URL can reuse it. Not renamed —
 * the behaviour is shared, the name is cosmetic, and a rename would churn
 * the committed classmap for nothing.
 *
 * @package BCC\Trust\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Support\PageCoverUrl;

if (!defined('ABSPATH')) {
    exit;
}

final class GroupCoverUrlRepository
{
    /** PeepSo's own meta key for a group's cover upload. */
    public const META_KEY = 'group_cover_photo';

    /**
     * Cover URL per group id — `null` for a group with no cover, AND
     * `null` for every group when the read cannot be trusted.
     *
     * ⚠⚠ THOSE TWO CASES ARE DELIBERATELY THE SAME ANSWER, and that is
     * the fail direction this surface wants: an unreadable cover must not
     * become an INVENTED one. A missing cover renders the frontend's
     * HALFTONE pattern (`CardFrontFace.tsx:306`), which is correct for
     * "no cover" and harmless for "could not tell". The monogram is the
     * CREST's fallback, a different element that draws either way.
     *
     * ⚠ The same halftone is what a cover that fails to LOAD falls back
     * to (`CardFrontFace.tsx:348`), so a rebased URL that 404s and a group
     * with no cover look identical to a viewer — which is why rebasing
     * onto our own origin is a safe refusal rather than a visible break.
     *
     * ⚠ Note this is the OPPOSITE direction from the members-tag purge,
     * where an unknown read must assume a change and purge. The hazards
     * are not the same: there, guessing "unchanged" serves a stale card to
     * everyone for a TTL; here, guessing a URL puts a wrong image on a
     * card. Each unknown resolves towards the harmless outcome, which is
     * why the two look inconsistent and are not.
     *
     * ⚠ Bounded by core: `PostMetaRepository::BATCH_MAX` ids per call, and
     * a larger call is REFUSED rather than truncated — so it answers null
     * and every group here reads as "no cover". Both producers iterate a
     * bounded page far below that limit; a future caller holding more must
     * chunk before calling.
     *
     * @param  list<int> $groupIds
     * @return array<int, string|null> group id => cover URL or null
     */
    public static function forGroups(array $groupIds): array
    {
        $ids = [];
        foreach ($groupIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        $ids = array_keys($ids);
        if ($ids === []) {
            return [];
        }

        /** @var array<int, null> $covers */
        $covers = array_fill_keys($ids, null);

        $rows = PostMetaRepository::valuesOrUnknown($ids, [self::META_KEY]);
        if ($rows === null) {
            // Untrusted read: every group reads as "no cover". See above.
            return $covers;
        }

        foreach ($ids as $id) {
            $values = $rows[$id][self::META_KEY] ?? [];
            // ⚠ LOWEST meta_id first (core's order). A group has one cover
            // row; taking the first keeps a corrupt duplicate from
            // changing which image a card shows between requests.
            $raw = $values[0] ?? '';
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }

            $covers[$id] = PageCoverUrl::onContentOrigin(esc_url_raw($raw));
        }

        return $covers;
    }
}
