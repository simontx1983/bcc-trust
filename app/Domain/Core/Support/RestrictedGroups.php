<?php

/**
 * RestrictedGroups — "which PeepSo groups may this viewer NOT see".
 *
 * The one definition of "restricted" (§11), used by the profile Blog tab,
 * which replaces its group gate with this list once a blog post can live
 * inside a group, and by the photo albums, which follow the tab's rule.
 *
 * ⚠ Membership here is the RANKED status, as in the "My Groups" feed:
 * getActiveMemberGroupIdsOrFail(), never getUserMemberGroupIds(). A pair can
 * carry a stale duplicate row (F-354), so a member row alone proves nothing;
 * only published groups count; and a failed read is null, not "no groups".
 *
 *   forViewerOrNull()       — the restricted set, or NULL when it cannot be
 *                             proven complete: the caller uses it as its
 *                             ONLY group gate and must fail closed.
 *   memberGroupsForViewer() — the groups the viewer belongs to, for the
 *                             members_only parity rule.
 *
 * The feeds pass no restricted-group list: bcc-core's `public_all` gate and
 * the F-23 syndication gate decide group posts there.
 *
 * @package BCC\Trust\Core\Support
 * @since §D6 group blogs
 */

namespace BCC\Trust\Core\Support;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Onchain\Repositories\HallRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class RestrictedGroups
{
    /**
     * Membership-lookup bound: the most bcc-core's ranked read answers.
     *
     * ⚠ A viewer in more than this many groups gets a truncated
     * membership list, so groups they really belong to stay on the
     * restricted list and their own group content is hidden from them.
     * That direction is SAFE: it hides more, never less.
     */
    private const MEMBER_GROUPS_LOOKUP = 200;

    /**
     * The bound to ask the non-open lookup for.
     *
     * {@see self::forViewerOrNull()} calls `getNonOpenGroupIdsStrict()`,
     * which returns null for a query error and for truncation and caches
     * neither, so an incomplete set is never served as complete. Kept in
     * step with bcc-core's `NONOPEN_DEFAULT_LIMIT`, which is private there.
     */
    private const NON_OPEN_BOUND = 500;

    /**
     * The groups the viewer may not see, or NULL when the non-open set may
     * be incomplete or the viewer's memberships could not be read. Every
     * non-open group, minus the published ones they are a member of; an
     * anonymous viewer (id <= 0) is restricted from all of them. A
     * community that is not published (an archived Hall is one) stays
     * restricted for its members too.
     *
     * For a caller that replaces a visibility gate with this list — the
     * profile Blog tab does exactly that — an incomplete list is not a
     * degraded answer, it is a LEAK: a restricted group missing from the
     * list is a group whose posts are shown. Such a caller must pass
     * null (keep its gate) rather than an under-populated list, and must
     * never substitute `[]`, which asserts "restricted from nothing".
     *
     * @return list<int>|null null = cannot prove complete, fail closed
     */
    public static function forViewerOrNull(int $viewerId): ?array
    {
        // STRICT: null for a query error AND for truncation, caching
        // neither. A [] here would be forwarded to the caller as "this
        // viewer is restricted from nothing", so null is the only safe
        // answer when the set cannot be proven.
        $nonOpen = PeepSoGroupRepository::getNonOpenGroupIdsStrict(self::NON_OPEN_BOUND);
        if ($nonOpen === null) {
            return null;
        }

        // A PROVEN-empty non-open set: nothing on the site is non-open, so
        // nothing is restricted. Because the strict lookup refuses to
        // answer on failure, this [] cannot be a disguised error.
        if ($nonOpen === []) {
            return [];
        }
        if ($viewerId <= 0) {
            return $nonOpen;
        }
        $myGroups = PeepSoGroupRepository::getActiveMemberGroupIdsOrFail($viewerId, self::MEMBER_GROUPS_LOOKUP);
        if ($myGroups === null) {
            return null;
        }
        if ($myGroups === []) {
            return $nonOpen;
        }

        // Membership lifts a non-open group's restriction, but not that of a
        // community that is not published (owner decision, 2026-12-22;
        // archived Halls came first, topic Halls 3b): bcc-core's list holds
        // every one of them, and their posts are hidden from everyone, their
        // own members too. Asked only about the denied groups this
        // viewer belongs to; a read that cannot be verified fails closed.
        $lifted = array_values(array_intersect($nonOpen, $myGroups));
        if ($lifted !== []) {
            try {
                $lifted = array_values(array_diff($lifted, HallRepository::unpublishedHallIdsAmong($lifted)));
            } catch (RepositoryReadFailure) {
                return null;
            }
        }

        return array_values(array_diff($nonOpen, $lifted));
    }

    /**
     * The groups the viewer BELONGS to, for the members_only parity rule:
     * a member reads every visibility, while a non-member of a group they
     * can merely SEE reads only public_group / public_all.
     *
     * ⚠ A short list is SAFE here in a way it is not for the deny list: it
     * makes the viewer look like a non-member of some group, which shows
     * LESS. So a read that did not run answers [], and the bound is not a
     * correctness problem.
     *
     * @return list<int>
     */
    public static function memberGroupsForViewer(int $viewerId): array
    {
        if ($viewerId <= 0) {
            return [];
        }

        return PeepSoGroupRepository::getActiveMemberGroupIdsOrFail($viewerId, self::MEMBER_GROUPS_LOOKUP) ?? [];
    }
}
