<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services\Feed;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PostEngagementRepository;
use BCC\Trust\Core\Repositories\PostGroupFactsRepository;
use BCC\Trust\Core\Services\FeedItemReportVisibility;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * F-346 — may THIS viewer repost or quote each of these posts? The batched
 * answer behind `permissions.can_repost` / `permissions.can_quote`.
 *
 * ── THE RULE IS THE WRITE ROUTES', NOT A COPY OF IT ─────────────────────
 * `POST /feed/:id/repost` and `/quote` refuse a root that is not public to
 * every member ({@see FeedItemReportVisibility::isPublicToEveryMember()}) and
 * a group post whose group the caller is not an active member of
 * ({@see \BCC\Trust\Core\Support\GroupInteractionGate::checkPost()}). This
 * asks both questions of the same code, so the button and the route cannot
 * disagree:
 *
 *   - the publicness rule runs through `isPublicGivenGroupFacts()`, the one
 *     implementation `isPublicToEveryMember()` itself delegates to, fed by
 *     two batched reads for the whole page instead of the route's per-post
 *     reads;
 *   - the membership rule is the route's own call
 *     (`GroupsService::resolveGroupAccess()`, `isMember === true`), made
 *     once per DISTINCT group and remembered for the call.
 *
 * ── WHAT IT DOES NOT ASK ────────────────────────────────────────────────
 * Whether the viewer may READ the post (a feed item is already one they were
 * shown, and a repost's root is read by the stage that calls this), whether
 * they are suspended or rate limited (like `can_report`, those are the
 * route's to refuse), and whether the post is their own (a member may repost
 * their own public post). A viewer who is not signed in is the CALLER's
 * answer, not this class's: it reads nothing for viewer 0.
 *
 * ── FAIL CLOSED ─────────────────────────────────────────────────────────
 * Anything that cannot be read is `false` for that post, or `null` for the
 * whole answer. Never `true` on an unreadable fact: a wrong `true` shows a
 * button whose request the route would refuse; a wrong `false` hides one.
 *
 * ── N+1 ─────────────────────────────────────────────────────────────────
 * Two statements for the page (the posts' facts, their group meta) plus one
 * group-access read per DISTINCT group the page's group posts sit in (a
 * group post is only asked after it passed the publicness test, so a closed
 * group's non-public posts cost nothing), plus one author-profile-level read
 * per DISTINCT author of a post that reached that step (PeepSo's per-user
 * object, which the page's author hydration has normally already loaded).
 * Cache: none of its own; the result is part of a response that is `no-store`
 * for a signed-in reader, and viewer 0 never reaches here.
 */
final class RepostAffordanceResolver
{
    /**
     * @param list<int> $actIds the posts the page's buttons act on: an
     *        ordinary post's own act id, a repost's ROOT act id
     * @return array<int, bool>|null act id => may this viewer repost and
     *         quote it; every id asked for is present. Null when the read as
     *         a whole could not be trusted (the caller treats every id as
     *         refused).
     */
    public static function allowedFor(array $actIds, int $viewerId): ?array
    {
        $ids = [];
        foreach ($actIds as $actId) {
            $actId = (int) $actId;
            if ($actId > 0) {
                $ids[$actId] = $actId;
            }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return [];
        }
        if ($viewerId <= 0) {
            return array_fill_keys($ids, false);
        }

        $facts = PostEngagementRepository::repostabilityFactsFor($ids);
        if ($facts === null) {
            return null;
        }

        $postIds = [];
        foreach ($facts as $fact) {
            $postIds[$fact['post_id']] = $fact['post_id'];
        }
        $groupFacts = $postIds === [] ? [] : PostGroupFactsRepository::forPosts(array_values($postIds));
        if ($groupFacts === null) {
            return null;
        }

        return self::decide(
            $ids,
            $facts,
            $groupFacts,
            static fn(int $groupId): bool => self::viewerIsActiveMember($viewerId, $groupId)
        );
    }

    /**
     * The decision, from facts already read. Split from the reads so the
     * rule can be tested without a database; nothing else calls it.
     *
     * @internal
     * @param list<int> $ids
     * @param array<int, array{post_id: int, author_id: int, access: int}> $facts act id => the post's facts
     * @param array<int, array<string, mixed>|null> $groupFacts post id => group facts, null = unreadable
     * @phpstan-param array<int, array{group_raw: string, group_ids: list<int>, visibility: string, privacy_at_post: string}|null> $groupFacts
     * @param callable(int): bool $viewerIsMember the write gate's membership answer for one group id
     * @return array<int, bool>
     */
    public static function decide(array $ids, array $facts, array $groupFacts, callable $viewerIsMember): array
    {
        /** @var array<int, bool> $memberOf group id => active member */
        $memberOf = [];
        $out      = [];
        foreach ($ids as $actId) {
            $out[$actId] = false;

            $fact = $facts[$actId] ?? null;
            if ($fact === null) {
                continue; // not a published top-level post: nothing to repost
            }

            // A missing entry is NOT "no group": it is null, which refuses.
            $postGroupFacts = $groupFacts[$fact['post_id']] ?? null;
            $activity       = (object) [
                'act_external_id' => $fact['post_id'],
                'act_user_id'     => $fact['author_id'],
                'act_access'      => $fact['access'],
            ];
            if (!FeedItemReportVisibility::isPublicGivenGroupFacts($activity, $postGroupFacts)) {
                continue;
            }

            // Public passed, so the facts are in hand. The route gates the
            // FIRST group id (GroupInteractionGate::checkPost): so does this.
            $groupId = $postGroupFacts === null ? 0 : (int) $postGroupFacts['group_raw'];
            if ($groupId > 0) {
                $memberOf[$groupId] ??= $viewerIsMember($groupId);
                if ($memberOf[$groupId] !== true) {
                    continue;
                }
            }

            $out[$actId] = true;
        }

        return $out;
    }

    /** The write gate's own membership answer, refused on any failure. */
    private static function viewerIsActiveMember(int $viewerId, int $groupId): bool
    {
        try {
            $access = Plugin::instance()->groupsService()->resolveGroupAccess($viewerId, $groupId);
        } catch (\Throwable $e) {
            return false;
        }

        return $access !== null && $access['isMember'] === true;
    }
}
