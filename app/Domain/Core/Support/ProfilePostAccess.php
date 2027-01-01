<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Permissions\Permissions;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Core\Repositories\UserMetaRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one rule for posts on other members' profiles: who sees them, and who
 * may write one. Every door to such a post asks here.
 *
 * SEEING takes three things: a signed-in viewer who may open the OWNER's
 * profile, an AUTHOR this viewer may see, and no block between author and
 * owner. The author's level alone, which every other post is judged by, is
 * not enough.
 *
 * What hangs on such a post follows the post: its comments, stokes and
 * reports ask {@see maySee()}, a bell asks {@see wouldShowTo()}.
 *
 * ⚠ CURRENT VIEWER ONLY, except wouldShowTo(). PeepSo answers for the
 * signed-in member, so a $viewerId that isn't the request's user gets "no".
 *
 * ⚠ A read that can't answer never opens anything, with one exception: the
 * suspension of an author, which hides nothing when it can't be read. That
 * is the rule of the whole site ({@see ProfileAccess::suspendedAuthorsHiddenFrom()}).
 */
final class ProfilePostAccess
{
    /** The owner's own setting, "Who can post on my profile". */
    public const OWNER_SETTING = 'peepso_profile_post_acc';

    /** PeepSo's "Members" level: the widest group that may write. */
    private const LEVEL_MEMBERS = 20;

    public const REFUSED_OFF            = 'feature_off';
    public const REFUSED_OWN_PROFILE    = 'own_profile';
    public const REFUSED_RESTRICTED     = 'sender_restricted';
    public const REFUSED_PROFILE_CLOSED = 'profile_closed';
    /** Also the answer for a block, so that it doesn't tell a block apart. */
    public const REFUSED_OWNER_CLOSED   = 'owner_closed';
    public const REFUSED_WRITER_PRIVATE = 'writer_private';
    public const REFUSED_UNKNOWN        = 'unavailable';

    /**
     * Is this activity a post on somebody's profile? Ask it about the POST's
     * row: a comment has a kind of its own.
     */
    public static function isProfilePost(?object $activity): bool
    {
        return (int) ($activity->act_module_id ?? 0) === FeedItemNormalizer::PROFILE_POST_MODULE_ID;
    }

    /** The member whose profile this post is on; 0 for any other kind of post. */
    public static function profileOwnerOf(?object $activity): int
    {
        return self::isProfilePost($activity) ? (int) ($activity->act_owner_id ?? 0) : 0;
    }

    /** May this viewer open the section on this member's profile at all? */
    public static function mayOpen(int $viewerId, int $ownerId): bool
    {
        return self::isCurrentViewer($viewerId)
            && $ownerId > 0
            && ProfileAccess::canViewProfile($ownerId);
    }

    /**
     * Of these authors, the ones whose posts on $ownerId's profile this
     * viewer sees. The caller has asked {@see mayOpen()} first. One batch
     * for a page of posts.
     *
     * A block between author and owner hides the post from everyone, staff
     * and the author included.
     *
     * @param list<int> $authorIds
     * @return array<int, true>|null author ids as keys; null = can't tell
     */
    public static function visibleAuthors(int $viewerId, int $ownerId, array $authorIds): ?array
    {
        $ids = array_values(array_unique(array_filter($authorIds, static fn (int $id): bool => $id > 0)));
        if ($ids === [] || $ownerId <= 0 || !self::isCurrentViewer($viewerId)) {
            return [];
        }

        $blocked = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($ownerId, $ids);
        if ($blocked === null) {
            return null;
        }
        $ids = array_values(array_filter($ids, static fn (int $id): bool => !isset($blocked[$id])));

        // false: this is not a search, so "hide me from search" doesn't count.
        $visible   = ProfileAccess::filterVisible($ids, false);
        $suspended = ProfileAccess::suspendedAuthorsHiddenFrom($visible, $viewerId);

        return array_fill_keys(array_values(array_diff($visible, $suspended)), true);
    }

    /**
     * Does this viewer see this one post, and so its comments? Whether it is
     * still there (published, not hidden) is the caller's question.
     *
     * @param object $post the post's activity row
     * @return bool|null null = can't tell
     */
    public static function maySee(int $viewerId, object $post): ?bool
    {
        $ownerId  = self::profileOwnerOf($post);
        $authorId = (int) ($post->act_user_id ?? 0);
        if ($authorId <= 0 || !self::mayOpen($viewerId, $ownerId)) {
            return false;
        }
        $authors = self::visibleAuthors($viewerId, $ownerId, [$authorId]);

        return $authors === null ? null : isset($authors[$authorId]);
    }

    /**
     * maySee() for somebody who isn't the request's user: whoever a bell
     * about this post would go to. Stricter where PeepSo can't be asked
     * about somebody else (the level "friends", a site administrator's
     * exception), and a level or a block that can't be read is a no: a
     * missing bell is the cheap mistake.
     */
    public static function wouldShowTo(int $memberId, object $post): bool
    {
        $ownerId  = self::profileOwnerOf($post);
        $authorId = (int) ($post->act_user_id ?? 0);
        if ($memberId <= 0 || $ownerId <= 0 || $authorId <= 0) {
            return false;
        }

        $others = array_diff([$ownerId, $authorId], [$memberId]);
        foreach ($others as $otherId) {
            $level = ProfileAccess::canonicalProfileLevelFor($otherId);
            if ($level === null || $level > self::LEVEL_MEMBERS) {
                return false;
            }
        }

        return PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($authorId, [$ownerId, $memberId]) === []
            && PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($ownerId, [$memberId]) === []
            && ProfileAccess::suspendedAuthorsHiddenFrom(array_values($others), $memberId) === [];
    }

    /**
     * Why this member may NOT comment under a post on this profile, or null
     * when they may. The caller has checked that they see the post.
     *
     * The owner can always answer on their own profile, also when it takes no
     * posts. Everybody else follows the owner's choice, the post's author
     * included.
     */
    public static function commentRefusal(int $writerId, int $ownerId): ?string
    {
        if (!ProfilePostSettings::isOn()) {
            return self::REFUSED_OFF;
        }
        if (self::isRestricted($writerId)) {
            return self::REFUSED_RESTRICTED;
        }

        return $writerId === $ownerId ? null : self::ownerRefusal($writerId, $ownerId, true);
    }

    /**
     * Why this member may NOT write on this profile, or null when they may.
     * The daily limits are ProfilePostService's.
     *
     * $fresh reads the owner's setting from the database again. Pass it right
     * before writing.
     */
    public static function writeRefusal(int $writerId, int $ownerId, bool $fresh): ?string
    {
        if (!ProfilePostSettings::isOn()) {
            return self::REFUSED_OFF;
        }
        if (self::isRestricted($writerId)) {
            return self::REFUSED_RESTRICTED;
        }
        if ($writerId === $ownerId) {
            return self::REFUSED_OWN_PROFILE;
        }
        if (!self::mayOpen($writerId, $ownerId)) {
            return self::REFUSED_PROFILE_CLOSED;
        }

        $refused = self::ownerRefusal($writerId, $ownerId, $fresh);
        if ($refused !== null) {
            return $refused;
        }

        // A writer whose own profile is closed would write without a name
        // the owner can see.
        $level = ProfileAccess::canonicalProfileLevelFor($writerId);
        if ($level === null) {
            return self::REFUSED_UNKNOWN;
        }

        return $level > self::LEVEL_MEMBERS ? self::REFUSED_WRITER_PRIVATE : null;
    }

    /**
     * Does the owner take posts on their profile? Their own view only: for
     * anybody else this is null, because next to "you can't write here" it
     * would tell a block apart. Null also when it can't be read.
     */
    public static function ownerAllows(int $viewerId, int $ownerId): ?bool
    {
        return $viewerId === $ownerId && self::isCurrentViewer($viewerId)
            ? self::ownerTakesPosts($ownerId, false)
            : null;
    }

    /** The owner's own choice, and a block in either direction. */
    private static function ownerRefusal(int $writerId, int $ownerId, bool $fresh): ?string
    {
        $takesPosts = self::ownerTakesPosts($ownerId, $fresh);
        $blocked    = PeepSoBlockRepository::getMutuallyBlockedSetOrUnknown($ownerId, [$writerId]);
        if ($takesPosts === null || $blocked === null) {
            return self::REFUSED_UNKNOWN;
        }

        return !$takesPosts || isset($blocked[$writerId]) ? self::REFUSED_OWNER_CLOSED : null;
    }

    /**
     * Never chosen means yes, as the setting has always said. Anything
     * stricter than "Members", or not a level at all, means no.
     *
     * ⚠ Read here and not through PeepSo, whose getter answers "Members"
     * for "never chosen" and for "couldn't read" alike.
     */
    private static function ownerTakesPosts(int $ownerId, bool $fresh): ?bool
    {
        $stored = UserMetaRepository::firstValuesOrUnknown([$ownerId], [self::OWNER_SETTING], $fresh);
        if ($stored === null) {
            return null;
        }
        $level = trim($stored[$ownerId][self::OWNER_SETTING] ?? '');
        if ($level === '') {
            return true;
        }

        return ctype_digit($level) && (int) $level <= self::LEVEL_MEMBERS;
    }

    /** Suspended (an unread suspension counts as one, administrators too) or banned. */
    private static function isRestricted(int $memberId): bool
    {
        return !Permissions::is_not_suspended($memberId, false)
            || (class_exists('PeepSoUser') && \PeepSoUser::get_instance($memberId)->get_user_role() === 'ban');
    }

    private static function isCurrentViewer(int $viewerId): bool
    {
        return $viewerId > 0 && $viewerId === get_current_user_id();
    }
}
