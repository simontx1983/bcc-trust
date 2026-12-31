<?php

namespace BCC\Trust\Core\Services\Feed;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Trust\Core\Support\AuthoredPostKinds;
use Closure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * F-346 reposts and quotes — the READ SIDE of a feed page.
 *
 * The write routes (`RepostEndpoint`) shipped first and left the feed blind
 * to them: a plain repost came back as an empty card and nothing said what
 * it republished. This stage runs AFTER {@see FeedHydrationPipeline} on the
 * same page and adds, per item:
 *
 *   - `repost_of`              the ROOT post, as a full hydrated item, or null
 *   - `repost_of_unavailable`  true only on a QUOTE whose root this viewer
 *                              may not read
 *   - `repost_count`           distinct members with a PLAIN repost (int|null)
 *   - `quote_count`            quote posts, a raw total (int|null)
 *   - `viewer_has_reposted`    this viewer has a PLAIN repost of it
 *
 * ── THE RULES, all from contract §4.28 (decided 2026-11-18, re-ratified
 *    2026-11-24) ───────────────────────────────────────────────────────────
 * 1. The root is re-gated PER VIEWER AT READ TIME, by the permalink's own
 *    ladder ({@see FeedRankingService::visibleActivity()}: blocks, caution
 *    tier, moderation hide, §F-02, group rules). It is never trusted from
 *    write time, because the root's audience can narrow afterwards.
 * 2. A PLAIN repost whose root the viewer cannot read is DROPPED WHOLE: it
 *    carries nothing of its own.
 * 3. A QUOTE in that situation is KEPT, with `repost_of: null` and
 *    `repost_of_unavailable: true`. The quote is the reposter's own words.
 *    ⚠ The marker carries no author, no group, no id, and NO COUNT: the
 *    item's `repost_count` / `quote_count` are null and
 *    `viewer_has_reposted` false, so the numbers of a post the viewer may
 *    not see are never disclosed.
 * 4. The same neutral answer holds when readability could not be VERIFIED
 *    (a failed gate read): an unverified root is never shown.
 *    ⚠ Except for VIEWER 0, which is every anonymous read and in particular
 *    the shared, cached `/feed/hot` build: there a failed read (of a root,
 *    or of the lookup that finds the reposts) is rethrown, so a transient
 *    failure answers 503 and is never written into a payload cached for
 *    everyone, exactly as the exclusion lists already behave.
 *
 * ── WHAT THE COUNTS ARE ABOUT ───────────────────────────────────────────
 * PeepSo stores the ROOT on every repost, so a repost item's counts are its
 * ROOT's counts (reposting a repost reposts the root). An ordinary post's
 * counts are its own. A post nobody reposted reads 0, never null; null
 * means "could not read" and a client shows no number rather than a wrong
 * one.
 *
 * ── N+1 ─────────────────────────────────────────────────────────────────
 * One statement finds which items of the page are reposts. Roots are read
 * once per DISTINCT root (the permalink ladder is per post; at most one per
 * item of a ≤50 page, and none for a page without reposts) and hydrated in
 * ONE pipeline pass. The three counts and the viewer's own reposts are three
 * grouped statements for the whole page. The viewer's block/hide/caution
 * lists are read once, not per root (the loader is handed one memoised
 * {@see ViewerExclusions}).
 *
 * ── CACHE ───────────────────────────────────────────────────────────────
 * On the shared `/feed/hot` payload (hydrated at viewer 0, cached) every
 * viewer-specific part is the ANONYMOUS answer: `viewer_has_reposted` is
 * false and the root is the one an anonymous reader may see, exactly like
 * `viewer_reaction` and the can_* permissions there. The per-viewer filter
 * that already runs after that cache then re-checks the root's author
 * against the signed-in reader's blocks (see
 * {@see FeedRankingService::keepRepostRootsVisibleOrNull()}).
 */
final class RepostReadSide
{
    /**
     * @param Closure(int, int): (array<string, mixed>|null) $loadRoot
     *     the permalink ladder for one ROOT act id and viewer; null = not
     *     readable by that viewer. May throw ActivityReadFailedException.
     * @param Closure(list<array<string, mixed>>, int): list<array<string, mixed>> $hydrate
     *     the feed hydration pipeline, for the roots that passed
     */
    public function __construct(
        private readonly Closure $loadRoot,
        private readonly Closure $hydrate,
        private readonly RepostEngagementSource $source
    ) {
    }

    /**
     * @param list<array<string, mixed>> $items a hydrated page
     * @return list<array<string, mixed>> the page with repost fields added, plain reposts of an unreadable root removed
     * @throws ActivityReadFailedException only for viewer 0 (the shared build), see the class docblock
     */
    public function apply(array $items, int $viewerId): array
    {
        $candidates = self::candidateActIds($items);
        if ($candidates === []) {
            return $items;
        }

        $links = $this->linksOrUnknown($candidates, $viewerId);
        if ($links === null) {
            // A signed-in page is built for one reader and never cached: add
            // nothing, so an unreadable lookup never presents as "not a
            // repost" with fields that claim to know.
            return $items;
        }

        $roots = $this->rootsOf($links, $candidates, $viewerId);

        // The ids whose counts the page shows: an ordinary post's own id,
        // and the ROOT of every repost whose root is readable.
        $countIds = [];
        foreach ($candidates as $actId) {
            if (!isset($links[$actId])) {
                $countIds[$actId] = $actId;
            } elseif (($roots[$links[$actId]['root']] ?? null) !== null) {
                $countIds[$links[$actId]['root']] = $links[$actId]['root'];
            }
        }
        $ids         = array_values($countIds);
        $repostCount = $ids === [] ? [] : $this->source->repostCountsFor($ids);
        $quoteCount  = $ids === [] ? [] : $this->source->quoteCountsFor($ids);
        $mine        = ($ids === [] || $viewerId <= 0) ? [] : ($this->source->viewerRepostedFor($ids, $viewerId) ?? []);
        // ⚠ An unreadable answer is "not allowed" for every card, never
        // "allowed": a wrong `false` hides a button, a wrong `true` shows
        // one the route would refuse.
        $allowed     = ($ids === [] || $viewerId <= 0) ? [] : ($this->source->repostableFor($ids, $viewerId) ?? []);

        $out = [];
        foreach ($items as $idx => $item) {
            $actId = $candidates[$idx] ?? 0;
            if ($actId === 0) {
                $out[] = $item;
                continue;
            }

            $link = $links[$actId] ?? null;
            if ($link === null) {
                $out[] = self::withAffordance($item, $viewerId, $allowed[$actId] ?? false) + [
                    'repost_of'             => null,
                    'repost_of_unavailable' => false,
                    'repost_count'          => $repostCount[$actId] ?? null,
                    'quote_count'           => $quoteCount[$actId] ?? null,
                    'viewer_has_reposted'   => isset($mine[$actId]),
                ];
                continue;
            }

            $rootId = $link['root'];
            $root   = $roots[$rootId] ?? null;
            if ($root === null) {
                if ($link['plain']) {
                    continue; // rule 2: nothing of its own to show
                }
                // The root is not readable: the write routes answer 404 for
                // it, so neither button is offered.
                $out[] = self::withAffordance($item, $viewerId, false) + [
                    'repost_of'             => null,
                    'repost_of_unavailable' => true,
                    'repost_count'          => null,
                    'quote_count'           => null,
                    'viewer_has_reposted'   => false,
                ];
                continue;
            }

            $counts = [
                'repost_count'        => $repostCount[$rootId] ?? null,
                'quote_count'         => $quoteCount[$rootId] ?? null,
                'viewer_has_reposted' => isset($mine[$rootId]),
            ];
            // A repost's buttons act on its ROOT (reposting a repost reposts
            // the root), so the card and the root nested in it carry the
            // root's one answer.
            $rootAllowed = $allowed[$rootId] ?? false;
            $out[] = self::withAffordance($item, $viewerId, $rootAllowed) + [
                'repost_of'             => self::withAffordance($root, $viewerId, $rootAllowed) + $counts + ['repost_of' => null, 'repost_of_unavailable' => false],
                'repost_of_unavailable' => false,
            ] + $counts;
        }

        return $out;
    }

    /**
     * `permissions.can_repost` and `permissions.can_quote` on one item.
     *
     * The decided shape (contract §3.3, 2026-11-24) is the post-local two-key
     * entry `{ allowed, unlock_hint }` with NO `reason_code`, as `can_report`
     * and `can_delete`. Both keys always carry the same answer: the write
     * routes apply one rule to a repost and to a quote.
     *
     * A signed-in viewer's entry says `allowed` and never a hint: the rule
     * is about the post, so no action of theirs unlocks it. An anonymous
     * reader (and the shared `/feed/hot` build, viewer 0) gets `allowed:
     * false` with the sign-in hint, and nothing was read for them.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function withAffordance(array $item, int $viewerId, bool $allowed): array
    {
        $signedIn    = $viewerId > 0;
        $permissions = is_array($item['permissions'] ?? null) ? $item['permissions'] : [];

        $permissions['can_repost'] = [
            'allowed'     => $signedIn && $allowed,
            'unlock_hint' => $signedIn ? null : 'Sign in to repost.',
        ];
        $permissions['can_quote'] = [
            'allowed'     => $signedIn && $allowed,
            'unlock_hint' => $signedIn ? null : 'Sign in to quote.',
        ];
        $item['permissions'] = $permissions;

        return $item;
    }

    /**
     * Item index => act id, for the kinds a person can repost.
     *
     * Announcements are excluded: they take no engagement at all
     * (contract §4.32.15), and a repost is engagement that republishes.
     *
     * @param list<array<string, mixed>> $items
     * @return array<int, int>
     */
    private static function candidateActIds(array $items): array
    {
        $out = [];
        foreach ($items as $idx => $item) {
            $kind = $item['post_kind'] ?? null;
            if (!AuthoredPostKinds::isAuthored($kind) || $kind === 'announcement') {
                continue;
            }
            $rawId = is_string($item['id'] ?? null) ? $item['id'] : '';
            if (strncmp($rawId, 'feed_', 5) !== 0) {
                continue;
            }
            $actId = (int) substr($rawId, 5);
            if ($actId > 0) {
                $out[$idx] = $actId;
            }
        }

        return $out;
    }

    /**
     * The page without the plain reposts {@see apply()} drops, and with each
     * readable root in `repost_of`: which posts are shown, without the counts
     * and buttons.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     * @throws ActivityReadFailedException only for viewer 0, see the class docblock
     */
    public function withoutUnreadable(array $items, int $viewerId): array
    {
        $candidates = self::candidateActIds($items);
        $links      = $candidates === [] ? [] : $this->linksOrUnknown($candidates, $viewerId);
        if ($links === null || $links === []) {
            return $items;
        }

        $roots = $this->rootsOf($links, $candidates, $viewerId);
        $out   = [];
        foreach ($items as $idx => $item) {
            $link = $links[$candidates[$idx] ?? 0] ?? null;
            if ($link !== null) {
                $item['repost_of'] = $roots[$link['root']] ?? null;
                if ($item['repost_of'] === null && $link['plain']) {
                    continue; // rule 2
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Which of these are reposts; null when that could not be read.
     *
     * ⚠ Viewer 0 is the shared, cached hot build (and any anonymous read): a
     * page built WITHOUT the repost fields would be stored for everyone, a
     * plain repost showing as the empty card it was before this stage.
     * Rethrow, so it answers 503 and is not cached, exactly as a failed root
     * read does.
     *
     * @param array<int, int> $candidates
     * @return array<int, array{root: int, plain: bool}>|null
     */
    private function linksOrUnknown(array $candidates, int $viewerId): ?array
    {
        $links = $this->source->linksFor(array_values($candidates));
        if ($links === null && $viewerId <= 0) {
            throw new ActivityReadFailedException(
                '[bcc-trust] RepostReadSide: which items of the page are reposts could not be read. An empty answer would cache a page without its repost fields.'
            );
        }

        return $links;
    }

    /**
     * @param array<int, array{root: int, plain: bool}> $links
     * @param array<int, int> $candidates
     * @return array<int, array<string, mixed>|null>
     */
    private function rootsOf(array $links, array $candidates, int $viewerId): array
    {
        $rootIds = [];
        foreach ($candidates as $actId) {
            if (isset($links[$actId])) {
                $rootIds[$links[$actId]['root']] = $links[$actId]['root'];
            }
        }

        return $rootIds === [] ? [] : $this->loadRoots(array_values($rootIds), $viewerId);
    }

    /**
     * Each distinct root, read for this viewer and hydrated in one pass.
     *
     * @param list<int> $rootIds
     * @return array<int, array<string, mixed>|null> root act id => hydrated item, null when this viewer may not read it
     */
    private function loadRoots(array $rootIds, int $viewerId): array
    {
        $visible = [];
        foreach ($rootIds as $rootId) {
            try {
                $item = ($this->loadRoot)($rootId, $viewerId);
            } catch (ActivityReadFailedException $e) {
                if ($viewerId <= 0) {
                    throw $e; // never cache a failed read for everyone
                }
                $item = null; // rule 4: unverified = not shown
            }
            if ($item !== null) {
                $visible[] = $item;
            }
        }

        $hydrated = $visible === [] ? [] : ($this->hydrate)($visible, $viewerId);
        $byId     = [];
        foreach ($hydrated as $item) {
            $rawId = is_string($item['id'] ?? null) ? $item['id'] : '';
            if (strncmp($rawId, 'feed_', 5) === 0) {
                $byId[(int) substr($rawId, 5)] = $item;
            }
        }

        $out = [];
        foreach ($rootIds as $rootId) {
            $out[$rootId] = $byId[$rootId] ?? null;
        }

        return $out;
    }
}
