<?php
/**
 * MemberTargetAccess: may this member vouch for, or review, that member?
 *
 * ONE rule for the two things a member can publish about another member: a
 * vouch ({@see \BCC\Trust\Core\Services\AttestationService}) and a review
 * (REST/PostsEndpoint and Services/Vote/VoteEligibilityChecker, plus the
 * card's `can_review` in CardViewService).
 *
 *   OPEN         the actor may view the target's profile
 *                ({@see ProfileAccess::canViewProfile()}: the profile level
 *                plus suspension) and there is no block in either direction.
 *   NOT_FOUND    otherwise. The caller answers it exactly as a member who
 *                does not exist, so the answer names no reason.
 *   UNAVAILABLE  the block table could not be read. The caller answers a
 *                retryable 503; it never admits on an unknown.
 *
 * ⚠ CURRENT VIEWER ONLY: canViewProfile() judges the request's own user, so
 * $actorUserId must be that user. Every caller is a signed-in write, or that
 * same viewer's card.
 *
 * ⚠ The answer is about a PAIR. Never store it under a key that names only
 * the actor (VoteEligibilityChecker's cached verdict is one).
 *
 * Entity pages (validator, project, creator) are not members: this rule does
 * not apply to them.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\Repositories\PeepSoBlockRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberTargetAccess
{
    public const OPEN        = 'open';
    public const NOT_FOUND   = 'not_found';
    public const UNAVAILABLE = 'unavailable';

    /** The two refusals' sentences, the same wherever a write is refused. */
    public const NOT_FOUND_MESSAGE   = 'Target not found.';
    public const UNAVAILABLE_MESSAGE = 'We could not complete this right now. Please try again.';

    /**
     * The verdict for one target. It does not check that the member exists:
     * each caller resolves its target first.
     *
     * @return self::OPEN|self::NOT_FOUND|self::UNAVAILABLE
     */
    public static function check(int $actorUserId, int $targetUserId): string
    {
        if (!ProfileAccess::canViewProfile($targetUserId)) {
            return self::NOT_FOUND;
        }

        $blocked = PeepSoBlockRepository::isMutuallyBlockedOrUnknown($actorUserId, $targetUserId);
        if ($blocked === null) {
            return self::UNAVAILABLE;
        }

        return $blocked ? self::NOT_FOUND : self::OPEN;
    }

    /**
     * The verdict for every member on a page of cards, for DISPLAY: a fixed
     * two statements however many cards there are (the blocks, and
     * {@see ProfileAccess::filterVisible()}, the lists' batched profile
     * gate). A write always asks {@see check()}.
     *
     * filterVisible() also leaves out accounts a list never shows (banned,
     * unvalidated), so on a list their cards do not offer the action. One
     * member is asked with check() itself: that is a profile page, not a
     * list, and it is no more reads.
     *
     * @param list<int> $targetUserIds bounded by the caller's page size
     * @return array<int, self::OPEN|self::NOT_FOUND|self::UNAVAILABLE> keyed by member id
     */
    public static function checkMany(int $actorUserId, array $targetUserIds): array
    {
        if ($targetUserIds === []) {
            return [];
        }
        if (count($targetUserIds) === 1) {
            return [$targetUserIds[0] => self::check($actorUserId, $targetUserIds[0])];
        }

        $blocked = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($actorUserId, $targetUserIds);
        if ($blocked === null) {
            return array_fill_keys($targetUserIds, self::UNAVAILABLE);
        }

        // false: whether someone opted out of SEARCH says nothing about
        // whether their profile is open.
        $visible = array_fill_keys(ProfileAccess::filterVisible($targetUserIds, false), true);

        $out = [];
        foreach ($targetUserIds as $id) {
            $out[$id] = isset($visible[$id]) && !isset($blocked[$id]) ? self::OPEN : self::NOT_FOUND;
        }

        return $out;
    }
}
