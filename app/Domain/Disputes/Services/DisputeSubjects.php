<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Services;

use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\MemberTargetAccess;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What a dispute is about, as one member sees it: the page, or the member
 * whose review it is. The one rule for the list of open disputes, a dispute's
 * text and a vote on it, so they can't disagree.
 *
 *   a page:   published, and as PageAccess decides (a secret page only for
 *             its members, its author and admins);
 *   a member: as MemberTargetAccess decides (the profile is open to the
 *             viewer, no block in either direction); the member always.
 *
 * Whoever may not open it gets the answer for a dispute that doesn't exist.
 *
 * ⚠ CURRENT VIEWER ONLY, like MemberTargetAccess.
 *
 * @phpstan-type SubjectPage array{kind: string|null, title: string, url: string|null}
 */
final class DisputeSubjects
{
    /** The title of a dispute about a review of a member. */
    public const MEMBER_TITLE = 'Review of this member';

    /** The same, in the member's own list: only they can open such a dispute. */
    public const OWN_TITLE = 'A review of you';

    /**
     * Of these pages, the ones the viewer may open. A fixed number of reads,
     * however many pages.
     *
     * @param list<int> $pageIds at most PageAccess::HIDDEN_LIST_CAP
     * @phpstan-return array<int, SubjectPage> by page id
     * @throws RepositoryReadFailure when it can't be told
     */
    public static function forViewer(array $pageIds, int $viewerId): array
    {
        $members = [];
        $pages   = [];
        foreach (array_unique($pageIds) as $pageId) {
            if (MemberSelfPageService::isSelfPage($pageId)) {
                $members[$pageId] = MemberSelfPageService::ownerOfSelfPage($pageId);
            } elseif ($pageId > 0) {
                $pages[] = $pageId;
            }
        }

        return self::pages($pages, $viewerId) + self::members($members, $viewerId);
    }

    /**
     * @param list<int> $pageIds
     * @phpstan-return array<int, SubjectPage>
     */
    private static function pages(array $pageIds, int $viewerId): array
    {
        if ($pageIds === []) {
            return [];
        }
        $rows    = PageDiscoveryRepository::findSubjectPagesOrFail($pageIds);
        $visible = PageAccess::visibleAmongOrUnknown(
            array_map(static fn (object $row): int => (int) $row->post_author, $rows),
            $viewerId
        );
        if ($visible === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the pages\' privacy could not be read');
        }

        $out = [];
        foreach ($visible as $pageId) {
            $row  = $rows[$pageId];
            $kind = PageTypeMap::kindForStoredPageType((string) $row->page_type);
            $slug = $row->post_name;

            $out[$pageId] = [
                'kind'  => $kind,
                'title' => trim($row->post_title) !== '' ? trim($row->post_title) : $slug,
                'url'   => $kind !== null && $slug !== '' ? CardUrlMap::frontendUrl($kind, $slug) : null,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, int> $memberOf page id => member
     * @phpstan-return array<int, SubjectPage>
     */
    private static function members(array $memberOf, int $viewerId): array
    {
        $others   = array_values(array_filter($memberOf, static fn (int $member): bool => $member !== $viewerId));
        $verdicts = MemberTargetAccess::checkMany($viewerId, $others) + [$viewerId => MemberTargetAccess::OPEN];
        if (in_array(MemberTargetAccess::UNAVAILABLE, $verdicts, true)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the members\' blocks could not be read');
        }

        $open = array_filter($memberOf, static fn (int $member): bool => $verdicts[$member] === MemberTargetAccess::OPEN);
        $rows = (new UserMiniRepository())->getRowsByIds(array_values($open));

        return array_map(static function (int $member) use ($rows): array {
            $handle = $rows[$member]['handle'] ?? null;

            return [
                'kind'  => 'member',
                'title' => self::MEMBER_TITLE,
                'url'   => $handle !== null ? CardUrlMap::frontendUrl('member', $handle) : null,
            ];
        }, $open);
    }
}
