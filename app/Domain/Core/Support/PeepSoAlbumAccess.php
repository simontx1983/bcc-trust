<?php
/**
 * PeepSoAlbumAccess — viewer-aware album-visibility gate.
 *
 * Mirrors `PeepSoPhotosAlbumModel::get_user_photos_album` privacy
 * grammar:
 *
 *   ACCESS_PUBLIC  (10) — visible to everyone
 *   ACCESS_MEMBERS (20) — visible to logged-in viewers
 *   ACCESS_FRIENDS (30) — visible to friends (+ owner). Honored only
 *                         when the Friends plugin is loaded; otherwise
 *                         degrades to PRIVATE (owner-only).
 *   ACCESS_PRIVATE (40) — visible to owner only
 *
 * The owner short-circuit happens before the access check so a viewer
 * looking at their own album always passes regardless of stored level.
 *
 * Replaces 2 inline copies that lived in:
 *   - UserAlbumsEndpoint::canView
 *   - UserAlbumPhotosEndpoint::canView
 *
 * `$isFriend` is passed in (not computed here) so callers can resolve
 * the friend-state once per request via {@see PeepSoFriendGate} and
 * pass the cached boolean into multiple `canView` calls (e.g. when
 * filtering a page of albums).
 *
 * TWO QUESTIONS, and an album read asks both:
 *   - {@see canView()}: may the viewer open this album?
 *   - {@see sourcePostIdsFor()}: which of the owner's photos in it may
 *     they see? A photo follows the audience of the post it came from.
 *
 * @package BCC\Trust\Core\Support
 * @since 2026-05-15 (cleanup pass)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\Feed\ViewerExclusions;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoAlbumAccess
{
    public const ACCESS_PUBLIC  = 10;
    public const ACCESS_MEMBERS = 20;
    public const ACCESS_FRIENDS = 30;
    public const ACCESS_PRIVATE = 40;

    /**
     * The "source post" of a photo that has none (`pho_post_id = 0`), as it
     * appears in {@see visibleSourcePostIds()}.
     */
    public const NO_SOURCE_POST = 0;

    /** Photo posts read per statement, and the most statements per gate. */
    private const POSTS_PER_READ = 500;
    private const MAX_READS      = 10;

    /**
     * Can the viewer see the album given its access level + their
     * relationship to the owner?
     *
     * @param int  $albumAccess Album's `pho_album_acc` enum (see ACCESS_* constants).
     * @param int  $viewerId    Current viewer's user_id (0 for anonymous).
     * @param bool $isSelf      Viewer === album owner.
     * @param bool $isFriend    Viewer is a PeepSo friend of the album owner.
     *                          Caller should pass the cached
     *                          {@see PeepSoFriendGate::areFriends} result;
     *                          when the Friends plugin is absent this
     *                          should always be false.
     */
    public static function canView(
        int $albumAccess,
        int $viewerId,
        bool $isSelf,
        bool $isFriend
    ): bool {
        if ($isSelf) {
            return true;
        }
        if ($albumAccess === self::ACCESS_PUBLIC) {
            return true;
        }
        if ($albumAccess === self::ACCESS_MEMBERS) {
            return $viewerId > 0;
        }
        if ($albumAccess === self::ACCESS_FRIENDS) {
            // ⛔⛔ DO NOT ADD AN ADMIN EXEMPTION HERE. This looks like an
            // oversight and is not: the user decided (2026-11-11) that
            // level-30 albums stay OWNER-ONLY, deliberately stricter than
            // profiles, which DO exempt admins via
            // {@see \BCC\Trust\Core\Support\ProfileAccess}.
            //
            // So an admin passes the §F-02 profile gate on
            // /users/:slug/albums and is then refused here, and that
            // asymmetry is the intended product behaviour rather than a
            // gap between two gates.
            //
            // ⚠ Since peepso-friends was removed from production
            // (2026-11-11, F-178) `$isFriend` is ALWAYS false — the gate
            // short-circuits when `PeepSoFriendsModel` is absent — so this
            // arm now resolves to owner-only in practice as well as by
            // policy. That is the fail-closed direction and is correct;
            // BCC has no friends feature.
            return $isFriend;
        }
        // ACCESS_PRIVATE and any unknown enum default to owner-only.
        return false;
    }

    /**
     * {@see visibleSourcePostIds()} for the two album routes, or null when a
     * read that decides did not run.
     *
     * ⚠ FAIL CLOSED: on null both routes answer 503 `bcc_unavailable`
     * (`FeedUnavailable`), as the profile's Activity and Blog tabs do.
     *
     * @return list<int>|null
     */
    public static function sourcePostIdsFor(int $ownerId, int $viewerId): ?array
    {
        try {
            return self::visibleSourcePostIds(
                $ownerId,
                Plugin::instance()->feedRankingService()->viewerExclusions($viewerId)
            );
        } catch (ActivityReadFailedException $e) {
            Logger::warning('[PeepSoAlbumAccess] photo audience unreadable; answering 503', [
                'owner_id' => $ownerId,
                'error'    => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The posts whose photos this viewer may see in $ownerId's albums: a
     * photo in an album follows the audience of the post it came from.
     *
     * NOT FOR THE OWNER, whose own albums show every photo they hold. The
     * caller short-circuits that case.
     *
     * ⚠ THE RULE IS THE PROFILE'S EXISTING ONE, not a new ladder. Both reads
     * are bcc-core's `PeepSoActivityRepository::getActivities()`, the query
     * behind every feed, with the arguments the two profile tabs already
     * pass. A post counts when either tab would show it:
     *   1. the Activity tab (`FeedRankingService::getActivityForAuthor()`):
     *      posts outside groups, and group posts shared with everyone;
     *   2. the Blog tab (`BlogService::getUserBlog()`,
     *      GROUP_GATE_VIEWER_ACCESS): a member of the post's group sees it at
     *      any visibility, a non-member of an OPEN group sees what the group
     *      shows non-members, and a non-open group's posts are for members.
     * So the rest comes with it: published posts only, no comments, no page
     * content, the moderation-hidden list, the shadow-limit, and §F-02 with
     * its one admin exemption ({@see ProfileAccess::postVisibilityArgs()}).
     *
     * ⚠ A read that did not run THROWS; it is never "no posts" or "visible"
     * here ({@see sourcePostIdsFor()} decides what the routes do). That
     * includes a non-open group list that cannot be proven complete: the Blog
     * tab then keeps only its stricter gate, but an album says how many photos
     * it has, so a shortened one would look complete.
     *
     * Bounded: at most {@see MAX_READS} statements of {@see POSTS_PER_READ}
     * posts per gate, newest first, and one statement per gate for a member
     * with fewer photo posts than that. Posts past the ceiling are left out.
     *
     * @param ViewerExclusions $exclusions the viewer's lists
     *        (`FeedRankingService::viewerExclusions()`); also names the viewer,
     *        who must be the request's user
     * @return list<int> wp_post ids; {@see NO_SOURCE_POST} when photos without
     *         a post, which have only the album's own access, may be shown
     * @throws ActivityReadFailedException when a read that decides did not run
     */
    public static function visibleSourcePostIds(int $ownerId, ViewerExclusions $exclusions): array
    {
        if ($ownerId <= 0) {
            return [];
        }
        $viewerId = $exclusions->viewerId();

        // §K1 blocks, exact for this one author (F-54: the pre-filter list is
        // capped). A block hides every photo, those without a post included.
        $blocked = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($viewerId, [$ownerId]);
        if ($blocked === null) {
            throw new ActivityReadFailedException('[bcc-trust] PeepSoAlbumAccess: the block state could not be read.');
        }
        if (isset($blocked[$ownerId])) {
            return [];
        }

        $visible = [self::NO_SOURCE_POST => true];
        if (in_array($ownerId, $exclusions->excludedAuthorIds(), true)) {
            return array_keys($visible);
        }

        foreach (self::groupGates($viewerId) as [$restricted, $mode, $memberGroups]) {
            $visible += self::photoPostsUnder($ownerId, $exclusions, $restricted, $mode, $memberGroups);
        }

        return array_keys($visible);
    }

    /**
     * The group arguments of the two reads: the Activity tab's (none), then
     * the Blog tab's.
     *
     * ⚠ Membership is the RANKED read (F-354: a ban beside a stale member row
     * wins; an unpublished group is out). A group the plain membership list
     * names and the ranked one does not is put back on the restricted list, so
     * the two cannot disagree in the permissive direction.
     *
     * ⚠ The plain list answers [] on a failed read. So it never decides a
     * non-open group (the ranked list does), and when it misses a group the
     * ranked one proves, that is a read that did not run.
     *
     * @return list<array{0: list<int>|null, 1: string|null, 2: list<int>|null}> [restricted, mode, member groups]
     * @throws ActivityReadFailedException when the group list or the viewer's memberships could not be read
     */
    private static function groupGates(int $viewerId): array
    {
        // null = not provable: never substitute [], which would assert
        // "restricted from nothing" (RestrictedGroups::forViewerOrNull()).
        $restricted = RestrictedGroups::forViewerOrNull($viewerId);
        $nonOpen    = PeepSoGroupRepository::getNonOpenGroupIdsStrict();
        if ($restricted === null || $nonOpen === null) {
            throw new ActivityReadFailedException('[bcc-trust] PeepSoAlbumAccess: the non-open groups could not be read.');
        }

        $member = PeepSoGroupRepository::getActiveMemberGroupIdsOrFail($viewerId);
        if ($member === null) {
            throw new ActivityReadFailedException('[bcc-trust] PeepSoAlbumAccess: the viewer\'s groups could not be read.');
        }
        $claimed = RestrictedGroups::memberGroupsForViewer($viewerId);
        if (array_diff($member, $claimed) !== [] || array_intersect($restricted, $member) !== []) {
            throw new ActivityReadFailedException('[bcc-trust] PeepSoAlbumAccess: the viewer\'s group lists disagree.');
        }
        $restricted = array_values(array_unique(array_merge(
            $restricted,
            array_diff($nonOpen, $member),
            array_diff($claimed, $member)
        )));

        return [
            [null, null, null],
            [$restricted, PeepSoActivityRepository::GROUP_GATE_VIEWER_ACCESS, $member],
        ];
    }

    /**
     * $ownerId's photo posts that pass one set of group arguments.
     *
     * @param list<int>|null $restricted
     * @param list<int>|null $memberGroups
     * @return array<int, true> wp_post id => true
     * @throws ActivityReadFailedException when a read did not run
     */
    private static function photoPostsUnder(
        int $ownerId,
        ViewerExclusions $exclusions,
        ?array $restricted,
        ?string $mode,
        ?array $memberGroups
    ): array {
        $viewerId              = $exclusions->viewerId();
        $hidden                = $exclusions->hiddenActivityIds();
        [$friendIds, $enforce] = ProfileAccess::postVisibilityArgs($viewerId);

        $posts      = [];
        $cursorTime = null;
        $cursorId   = null;
        for ($read = 0; $read < self::MAX_READS; $read++) {
            // Positional, as BlogService passes them (§7).
            $rows = PeepSoActivityRepository::getActivities(
                [$ownerId],
                array_keys(FeedItemNormalizer::MODULE_TO_KIND, 'photo', true),
                $cursorTime,
                $cursorId,
                self::POSTS_PER_READ,
                null,  // excludedAuthorIds: the one author was checked above
                $hidden === [] ? null : $hidden,
                null,  // onlyForGroupId
                null,  // excludedGroupIds: INERT in bcc-core, never use it
                null,  // groupVisibilityIn
                null,  // hashtag
                null,  // hallFeed
                null,  // onlyForPageId
                $restricted,
                $mode,
                $memberGroups,
                $viewerId,
                $friendIds,
                $enforce,
                true   // throwOnReadFailure
            );
            foreach ($rows as $row) {
                $posts[(int) $row->act_external_id] = true;
            }

            $last = end($rows);
            if ($last === false || count($rows) < self::POSTS_PER_READ) {
                return $posts;
            }
            $cursorTime = $last->act_time;
            $cursorId   = (int) $last->act_id;
        }

        Logger::warning('[PeepSoAlbumAccess] photo-post ceiling reached; older photos are left out', [
            'owner_id' => $ownerId,
        ]);

        return $posts;
    }
}
