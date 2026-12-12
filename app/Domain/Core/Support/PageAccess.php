<?php
/**
 * PageAccess — may this viewer see this PeepSo page on its own?
 *
 * The one gate for every surface that shows a single page, or reads by
 * one page id: its card (`/cards/{type}/{id}`), its reviews, its vouches and
 * its watchers (`/entities/{kind}_card/{id}/reviews|attestations|watchers`).
 *
 * Checked cheapest first:
 *   1. The page's author. Some owners have no `member_owner` row yet
 *      (claims made before the F-299 owner backfill runs), and the
 *      membership rule below only knows rows.
 *   2. Site admins, through the one exemption every BCC privacy gate shares
 *      (ProfileAccess::viewerIsExemptFromVisibility), so moderators can open
 *      a secret page.
 *   3. Everyone else: bcc-core's shared rule (PeepSoPagePrivacy::isVisibleTo).
 *      A SECRET page is seen by its members and invitees only, and a failed
 *      read hides it.
 *
 * A caller that gets false must answer exactly as it answers for a page that
 * does not exist, so the answer never reveals that a secret page is there.
 *
 * A list that shows pages to ONE viewer (their watchlist, a feed page's page
 * labels) uses visibleAmong(): the same verdict for each page, with one
 * batched read instead of one per page.
 *
 * Discovery lists do not use this: they apply PeepSoPagePrivacy::notSecretSql()
 * and keep secret pages out for everyone, admins included.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\Repositories\PeepSoPagePrivacy;
use BCC\Trust\Core\Repositories\PageDiscoveryRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class PageAccess
{
    /**
     * The most secret pages one member list checks for a viewer (F-528).
     * Each one may cost a member check, so a list with more fails closed
     * rather than run them all: its read throws and the route answers 503.
     */
    public const HIDDEN_LIST_CAP = 100;

    /**
     * Refuse a member list that covers more than HIDDEN_LIST_CAP secret
     * pages (F-528): log it, count it, and throw, so the route answers 503.
     *
     * ⚠ Not a passing failure. The member's tab answers 503 to every other
     * viewer for as long as they stay over the cap, so any count on
     * `page_privacy` / `member_list_over_cap` means real members cannot be
     * read; the log line names the member and the list.
     *
     * A list of member CARDS (F-571: their reviews and disputes counts,
     * MemberSummaryPrefetcher::contentCountsFor()) is refused the same way
     * when its members together pass the cap, and names every member. Those
     * cards show the counts as 0 instead of the list answering 503.
     *
     * @param string $repository the reading repository's class
     * @param string $method     its method, usually `__FUNCTION__`
     * @param int    ...$memberIds the member, or every member of a card list
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure always
     */
    public static function refuseOverCap(string $repository, string $method, int ...$memberIds): never
    {
        \BCC\Core\Log\Logger::error('[bcc-trust] member list over the secret-page cap: refused rather than checked page by page', [
            'repository' => $repository,
            'method'     => $method,
            ...(count($memberIds) === 1 ? ['member_id' => $memberIds[0]] : ['member_ids' => array_values($memberIds)]),
            'cap'        => self::HIDDEN_LIST_CAP,
        ]);
        \BCC\Core\Observability\DegradationMetrics::record('page_privacy', 'member_list_over_cap');

        throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure($repository, $method, 'more secret pages than the list can check');
    }

    /** For a caller that already holds the page's post. */
    public static function viewerMaySee(\WP_Post $page, int $viewerId): bool
    {
        return self::decide((int) $page->ID, (int) $page->post_author, $viewerId);
    }

    /**
     * For a caller that reads by page id. An id that names no post has no
     * author, so only the admin exemption and the core rule apply; with no
     * privacy rows the rule says visible, and the caller goes on to give its
     * usual missing-page answer.
     *
     * @param bool|null $viewerIsExempt the VIEWER's admin exemption; null =
     *        the request's user's, which is right only when the viewer IS the
     *        request's user (see ProfileAccess::postVisibilityArgs()).
     */
    public static function viewerMaySeeId(int $pageId, int $viewerId, ?bool $viewerIsExempt = null): bool
    {
        if ($pageId <= 0) {
            return false;
        }
        $page = get_post($pageId);

        return self::decide($pageId, $page instanceof \WP_Post ? (int) $page->post_author : 0, $viewerId, $viewerIsExempt);
    }

    /**
     * Explicit-actor list variant: only the existing actual-author bypass
     * plus Core's canonical privacy verdict. Never the request admin's bypass.
     *
     * @param list<array{page_id:int,user_id:int}> $pairs
     * @param array<int,int> $pageAuthors strict published-page facts
     * @return array<string,bool>|null
     */
    public static function visiblePairs(array $pairs, array $pageAuthors): ?array
    {
        if (count($pairs) > 500 || count($pageAuthors) > 100) {
            return null;
        }
        $remaining = [];
        $out = [];
        foreach ($pairs as $pair) {
            $key = $pair['page_id'] . ':' . $pair['user_id'];
            if (self::isPageAuthor($pageAuthors[$pair['page_id']] ?? 0, $pair['user_id'])) {
                $out[$key] = true;
            } else {
                $remaining[] = $pair;
            }
        }
        $privacy = PeepSoPagePrivacy::visiblePairs($remaining);
        return $privacy === null ? null : $out + $privacy;
    }

    /**
     * Of $pageIds, the ones $viewerId may see: in input order, each id once.
     * The verdict for each is exactly viewerMaySeeId()'s.
     *
     * Batched for lists. One read finds which of the pages are SECRET, or
     * unreadable (PageDiscoveryRepository::findSecretOrUnknownIds); only
     * those go through the single-page check, and every other page is seen
     * by everyone. Admins skip the read.
     *
     * @param list<int> $pageIds
     * @param bool|null $viewerIsExempt as {@see viewerMaySeeId()}
     * @return list<int>
     */
    public static function visibleAmong(array $pageIds, int $viewerId, ?bool $viewerIsExempt = null): array
    {
        $pageIds = array_values(array_unique(array_filter(
            $pageIds,
            static fn (int $id): bool => $id > 0
        )));
        if ($pageIds === [] || ($viewerIsExempt ?? ProfileAccess::viewerIsExemptFromVisibility())) {
            return $pageIds;
        }

        $secret = array_flip(PageDiscoveryRepository::findSecretOrUnknownIds($pageIds));
        if ($secret === []) {
            return $pageIds;
        }

        return array_values(array_filter(
            $pageIds,
            static fn (int $id): bool => !isset($secret[$id]) || self::viewerMaySeeId($id, $viewerId, $viewerIsExempt)
        ));
    }

    /**
     * Of $pageIds, the ones $viewerId may NOT see: exactly the ids
     * visibleAmong() leaves out, in input order, each id once.
     *
     * For a list read in SQL, which leaves these pages out of both its rows
     * and its total (`page_id NOT IN (…)`), so the pages and the count agree.
     *
     * @param list<int> $pageIds
     * @param bool|null $viewerIsExempt as {@see viewerMaySeeId()}
     * @return list<int>
     */
    public static function hiddenAmong(array $pageIds, int $viewerId, ?bool $viewerIsExempt = null): array
    {
        $pageIds = array_values(array_unique(array_filter(
            $pageIds,
            static fn (int $id): bool => $id > 0
        )));
        $visible = array_flip(self::visibleAmong($pageIds, $viewerId, $viewerIsExempt));

        return array_values(array_filter(
            $pageIds,
            static fn (int $id): bool => !isset($visible[$id])
        ));
    }

    private static function decide(int $pageId, int $authorId, int $viewerId, ?bool $viewerIsExempt = null): bool
    {
        if (self::isPageAuthor($authorId, $viewerId)) {
            return true;
        }
        if ($viewerIsExempt ?? ProfileAccess::viewerIsExemptFromVisibility()) {
            return true;
        }
        return PeepSoPagePrivacy::isVisibleTo($pageId, $viewerId);
    }

    private static function isPageAuthor(int $authorId, int $viewerId): bool
    {
        return $viewerId > 0 && $authorId === $viewerId;
    }
}
