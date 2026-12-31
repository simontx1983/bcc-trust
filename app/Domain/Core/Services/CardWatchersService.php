<?php
/**
 * Card Watchers Service — composes the §V1.5
 * /entities/{kind}/{id}/watchers paginated list for the entity-profile
 * Watchers tab.
 *
 * "Watchers of card X" routes through the PeepSo follower graph: the
 * card maps to a wp_post, the post has an owner (post_author), and
 * the owner's followers are by definition the people watching the
 * card. Unclaimed cards have no resolvable owner (post_author = 0 or
 * a system user) — for those we return an empty page; the
 * frontend's Watchers tab renders "no watchers yet" copy that points
 * at claim as the way to anchor the graph.
 *
 * Same item shape + pagination as `/users/:handle/followers`
 * (offset-based MemberSummary list). Hydration goes through the same
 * shared {@see MemberCardPrefetcher}.
 *
 * Privacy (F-26): watchers are the OWNER's PeepSo followers, so the list
 * answers to the owner's PROFILE privacy, exactly like
 * `/users/:handle/followers`. When ProfileAccess::canViewProfile($owner)
 * says no (a private/members/friends profile the viewer can't read, or a
 * suspended owner per F-182), the list is refused with the same
 * ProfileAccess::forbidden() 403. The owner's `watching_hidden` flag still
 * does NOT propagate (watching an entity is a public trust signal); profile
 * privacy is a separate, stronger choice that does. An owner who hides the
 * NUMBER of their followers hides the number of this page's watchers too: the
 * names stay, `total` is 0, by the rule of the followers list ({@see UserFollowsService::totalFor()}).
 *
 * ⚠ The target must be a PUBLISHED `peepso-page` of the requested card kind.
 * This used to accept ANY post id and list its author's followers, so a
 * member's status-post or draft id listed that member's followers through
 * the profile gate's back door. A non-matching target gets the same empty
 * page a missing one does.
 *
 * ⚠ A SECRET page the viewer may not see (PageAccess: members, invitees, the
 * author and admins may) gets that same empty page too, and BEFORE the
 * owner's profile gate: a 403 for a hidden page would itself say "this page
 * exists".
 *
 * @package BCC\Trust\Core\Services
 * @since 2026-05-14 (Phase 2 entity tab parity)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PageFollowRepository;
use BCC\Trust\Core\Support\MemberCardPrefetcher;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Core\Support\PeepSoFriendGate;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class CardWatchersService
{
    public const DEFAULT_LIMIT = 24;
    public const MAX_LIMIT     = 100;

    public function __construct(private readonly PageFollowRepository $pageFollows = new PageFollowRepository())
    {
    }

    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   pagination: array{
     *     offset: int,
     *     limit: int,
     *     total: int,
     *     has_more: bool
     *   }
     * }|null  null = the owner's profile is not viewable (F-26) → 403
     */
    public function listWatchers(
        int $pageId,
        int $viewerId,
        int $offset = 0,
        int $limit = self::DEFAULT_LIMIT,
        string $cardKind = ''
    ): ?array {
        $offset = max(0, $offset);
        $limit  = max(1, min(self::MAX_LIMIT, $limit));

        if ($pageId <= 0) {
            return self::emptyPage($offset, $limit);
        }

        // A missing page answers an empty list.
        $post = get_post($pageId);
        if ($post === null) {
            return self::emptyPage($offset, $limit);
        }
        // F-26: only a published entity page of the requested kind. Any
        // other post id (a status post, a draft, another kind's page)
        // answers like a missing one.
        if ($post->post_type !== 'peepso-page'
            || $post->post_status !== 'publish'
            || ($cardKind !== ''
                && PageTypeMap::kindForStoredPageType((string) get_post_meta($pageId, '_bcc_page_type', true)) !== $cardKind)
        ) {
            return self::emptyPage($offset, $limit);
        }
        // A SECRET page this viewer may not see answers like a missing one,
        // and before the profile gate below, whose 403 would give it away.
        if (!PageAccess::viewerMaySee($post, $viewerId)) {
            return self::emptyPage($offset, $limit);
        }
        // Nobody runs this page, so nobody is named as watching it. The
        // page's number of watchers is public; the names are not.
        $ownerUserId = (int) $post->post_author;
        if ($ownerUserId <= 0) {
            return self::emptyPage($offset, $limit);
        }
        // F-26: the names answer to the owner's profile privacy and
        // suspension (F-02 + F-182), exactly as /users/:handle/followers
        // does. null → the caller's 403.
        if (!ProfileAccess::canViewProfile($ownerUserId)) {
            return null;
        }

        // §F-02 — a member whose profile is private must not be listed in
        // someone else's followers or in a page's watchers. bcc-core owns the rule;
        // this decides whether to apply it.
        //
        // ⚠⚠ THE COUNT AND THE LIST GET THE SAME ARGUMENTS. They are two
        // queries, so gating one and not the other renders "128
        // following" above seven rows — and the `$total === 0`
        // short-circuit below would return an empty page while the count
        // insisted otherwise. Any change here must change both.
        //
        // ⚠ Admins pass `false`, which is how bcc-core expects an admin
        // read to be expressed: the repository deliberately holds no
        // capability check. Same narrower `manage_options` notion the
        // profile gate uses, so a row and its profile always agree.
        $enforce   = !ProfileAccess::viewerIsExemptFromVisibility();
        $friendIds = PeepSoFriendGate::viewerFriendIdList($viewerId);

        try {
            $total   = $this->pageFollows->countWatchers($pageId, $viewerId, $friendIds, $enforce);
            $userIds = $total === 0
                ? []
                : $this->pageFollows->findWatcherIds($pageId, $limit, $offset, $viewerId, $friendIds, $enforce);
        } catch (RepositoryReadFailure) {
            // Logged by the repository. An empty list, as before.
            return self::emptyPage($offset, $limit);
        }
        if ($total === 0) {
            return [
                'items'      => [],
                'pagination' => self::pagination($offset, $limit, 0, false),
            ];
        }

        // What the viewer is told. $total itself still decides has_more, so
        // the list can be read to its end without the number.
        $shownTotal = UserFollowsService::totalFor($ownerUserId, $viewerId, $total, UserFollowsService::RELATION_FOLLOWERS);

        if ($userIds === []) {
            return [
                'items'      => [],
                'pagination' => self::pagination($offset, $limit, $shownTotal, false),
            ];
        }

        $prefetched = MemberCardPrefetcher::primeFor($userIds, $viewerId);

        $cardView = Plugin::instance()->cardViewService();
        $items    = [];
        foreach ($userIds as $userId) {
            $card = $cardView->getMemberCardForList($userId, $viewerId, $prefetched);
            if ($card === null) {
                continue;
            }
            $items[] = $card;
        }

        $hasMore = ($offset + count($userIds)) < $total;

        return [
            'items'      => $items,
            'pagination' => self::pagination($offset, $limit, $shownTotal, $hasMore),
        ];
    }

    /**
     * @return array{offset: int, limit: int, total: int, has_more: bool}
     */
    private static function pagination(int $offset, int $limit, int $total, bool $hasMore): array
    {
        return [
            'offset'   => $offset,
            'limit'    => $limit,
            'total'    => $total,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   pagination: array{
     *     offset: int,
     *     limit: int,
     *     total: int,
     *     has_more: bool
     *   }
     * }
     */
    private static function emptyPage(int $offset, int $limit): array
    {
        return [
            'items'      => [],
            'pagination' => self::pagination($offset, $limit, 0, false),
        ];
    }
}
