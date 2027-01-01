<?php

/**
 * The pages and communities a list of bells is about, and which of them its
 * reader can open today.
 *
 * A bell stays for months; its page or community can have been made secret or
 * taken down since, and its reader can have left. So a bell takes its link,
 * and any name that is read fresh, only from here: page(), claimedPage(),
 * announcementPage(), group() and hall() answer the number to link, or 0.
 *
 *   - Page: published, and PageAccess lets the reader see it.
 *   - Announcement: switched on and published, and its page is open.
 *   - Community: published, and when it is secret the reader is in it or
 *     invited to it, as for its own page (GroupsService::getGroup()).
 *
 * What can't be read counts as not open. So does a kind of bell that is not
 * listed here, and a number forRows() was not asked about.
 *
 * Asked once for a whole list (forRows()), never per bell.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Announcements\AnnouncementFeature;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\NotificationType;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class NotificationPlaces
{
    /** Kinds whose `external_id` is a page (or, for reviews, a member's own profile). */
    public const PAGE_KINDS = [
        NotificationType::REVIEW,
        NotificationType::REVIEW_REPLY,
        NotificationType::VALIDATOR_OWNERSHIP_GRANTED,
        NotificationType::VALIDATOR_OWNERSHIP_REMOVED,
        NotificationType::VALIDATOR_TEAM_ENDED,
    ];

    /** Kinds whose `external_id` is a community. */
    public const GROUP_KINDS = [
        NotificationType::HALL_POST,
        NotificationType::GROUP_JOIN_REQUESTED,
        NotificationType::GROUP_JOIN_APPROVED,
        NotificationType::GROUP_INVITED,
        NotificationType::COMMUNITY_OWNER_APPOINTED,
        NotificationType::HOLDER_COMMUNITY_LIVE,
        NotificationType::DELEGATOR_GROUP_REMOVED,
    ];

    /**
     * @param array<int, true>      $pages  open pages
     * @param array<int, GroupType> $groups open communities
     * @param array<int, list<int>> $claims claim id => the pages it was for
     * @param array<int, int>       $notices announcement id => its page
     */
    private function __construct(
        private readonly array $pages,
        private readonly array $groups,
        private readonly array $claims,
        private readonly array $notices
    ) {
    }

    /** Nothing is open. */
    public static function none(): self
    {
        return new self([], [], [], []);
    }

    /**
     * @param list<object> $rows     bell rows of one reader
     * @param int          $readerId that reader, who is the request's user
     */
    public static function forRows(array $rows, int $readerId): self
    {
        $pageIds  = [];
        $groupIds = [];
        $claims   = [];
        $notices  = [];
        foreach ($rows as $row) {
            $id   = isset($row->not_external_id) ? (int) $row->not_external_id : 0;
            $type = $row->not_type ?? '';
            if ($id <= 0) {
                continue;
            }
            if (in_array($type, self::PAGE_KINDS, true) && !MemberSelfPageService::isSelfPage($id)) {
                $pageIds[$id] = $id;
            } elseif (in_array($type, self::GROUP_KINDS, true)) {
                $groupIds[$id] = $id;
            } elseif ($type === NotificationType::CLAIM_BADGE_REMOVED && !isset($claims[$id])) {
                $claims[$id] = self::pagesOfClaim($id);
                foreach ($claims[$id] as $pageId) {
                    $pageIds[$pageId] = $pageId;
                }
            } elseif ($type === NotificationType::COMMENT_RECEIVED && (int) ($row->not_act_id ?? 0) === 0) {
                $notices[$id] = $id;
            }
        }
        $notices = self::pagesOfAnnouncements(array_values($notices));
        foreach ($notices as $pageId) {
            $pageIds[$pageId] = $pageId;
        }

        return new self(
            self::openPages(array_values($pageIds), $readerId),
            self::openGroups(array_values($groupIds), $readerId),
            $claims,
            $notices
        );
    }

    /** $pageId when the reader can open it, else 0. */
    public function page(int $pageId): int
    {
        return isset($this->pages[$pageId]) ? $pageId : 0;
    }

    /** The first page of the claim that the reader can open, else 0. */
    public function claimedPage(int $claimId): int
    {
        foreach ($this->claims[$claimId] ?? [] as $pageId) {
            if (isset($this->pages[$pageId])) {
                return $pageId;
            }
        }

        return 0;
    }

    /** The page of an announcement, when the reader can open both, else 0. */
    public function announcementPage(int $announcementId): int
    {
        return $this->page($this->notices[$announcementId] ?? 0);
    }

    /** $groupId when the reader can open it, else 0. */
    public function group(int $groupId): int
    {
        return isset($this->groups[$groupId]) ? $groupId : 0;
    }

    /** As group(), for a community that is a Hall. */
    public function hall(int $groupId): int
    {
        return ($this->groups[$groupId] ?? null) === GroupType::Hall ? $groupId : 0;
    }

    /**
     * @param list<int> $pageIds
     * @return array<int, true>
     */
    private static function openPages(array $pageIds, int $readerId): array
    {
        if ($pageIds === []) {
            return [];
        }
        // The posts and their meta in one read each; the links are built from them.
        _prime_post_caches($pageIds, false, true);

        $open = [];
        foreach (PageAccess::visibleAmong($pageIds, $readerId) as $pageId) {
            if (get_post_status($pageId) === 'publish') {
                $open[$pageId] = true;
            }
        }

        return $open;
    }

    /**
     * @param list<int> $groupIds
     * @return array<int, GroupType>
     */
    private static function openGroups(array $groupIds, int $readerId): array
    {
        if ($groupIds === []) {
            return [];
        }
        // Published groups only; privacy that can't be read is Secret.
        $contexts = Plugin::instance()->groupContextResolver()->forManyGroups($groupIds);
        $secret   = [];
        foreach ($contexts as $groupId => $context) {
            if ($context->privacy === PeepSoPrivacy::Secret) {
                $secret[] = $groupId;
            }
        }
        $statuses = $secret === [] ? [] : (PeepSoGroupRepository::findUserMembershipStatuses($readerId, $secret) ?? []);
        $inside   = [...CommentService::READ_ALLOWED_STATUSES, PeepSoGroupRepository::PENDING_INVITE];

        $open = [];
        foreach ($contexts as $groupId => $context) {
            if ($context->privacy !== PeepSoPrivacy::Secret || in_array($statuses[$groupId] ?? '', $inside, true)) {
                $open[$groupId] = $context->type;
            }
        }

        return $open;
    }

    /**
     * The pages of the announcements that are published. None while the
     * feature is off.
     *
     * @param list<int> $ids
     * @return array<int, int> announcement id => page id
     */
    private static function pagesOfAnnouncements(array $ids): array
    {
        if ($ids === [] || !AnnouncementFeature::isEnabled()) {
            return [];
        }
        _prime_post_caches($ids, false, false);

        $pages = [];
        foreach ($ids as $id) {
            $notice = get_post($id);
            if ($notice instanceof \WP_Post && $notice->post_type === AnnouncementPostType::POST_TYPE
                && $notice->post_status === 'publish' && (int) $notice->post_parent > 0) {
                $pages[$id] = (int) $notice->post_parent;
            }
        }

        return $pages;
    }

    /**
     * The pages a claim was for, read whatever its status: the bell is about
     * a claim that ended.
     *
     * @return list<int>
     */
    private static function pagesOfClaim(int $claimId): array
    {
        try {
            $claim = ClaimRepository::claimEntityStrict($claimId);

            return $claim !== null ? ClaimRepository::boundPagesFor($claim['entity_type'], $claim['entity_id']) : [];
        } catch (RepositoryReadFailure) {
            // The repository logged it. The bell keeps its text without a link.
            return [];
        }
    }
}
