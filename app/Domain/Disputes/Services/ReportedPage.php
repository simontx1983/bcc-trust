<?php

namespace BCC\Trust\Disputes\Services;

use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\FrontendRedirect;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The validator page a member is reported from.
 */
final class ReportedPage
{
    /**
     * The operator whose own words or links $viewerId sees on this page, or
     * null: nothing of that kind is shown to them, it is their own, or it
     * could not be read. The caller gives all of these the same answer.
     */
    public static function operatorShownTo(int $pageId, int $viewerId): ?int
    {
        try {
            $page = PageDiscoveryRepository::findSubjectPagesOrFail([$pageId])[$pageId] ?? null;
            if ($page === null || PageTypeMap::kindForStoredPageType((string) $page->page_type) !== 'validator') {
                return null;
            }

            $authorId = (int) $page->post_author;
            if (PageAccess::visibleAmongOrUnknown([$pageId => $authorId], $viewerId) !== [$pageId]) {
                return null;
            }

            $operator = ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId);
        } catch (RepositoryReadFailure $e) {
            return null; // the repository logged it
        }

        $operatorId = $operator['user_id'];
        if ($operatorId === null
            || $operatorId === $viewerId
            || !CardViewService::claimantMaySpeakForPage($authorId, $operatorId)
        ) {
            return null;
        }

        // As the card shows it: an address it leaves out doesn't count. The
        // name and the logo stand elsewhere on the page, not in the box.
        $shown = CardViewService::shapeOperatorProfile(
            (new OperatorProfileRepository())->findPublicForResolvedPages([$pageId => $operator])[$pageId] ?? null,
            null
        );
        if ($shown === null || array_filter([$shown['bio'], $shown['website_url'], ...array_values($shown['socials']), $shown['links']]) === []) {
            return null;
        }

        return $operatorId;
    }

    /**
     * Name and address of each page for the staff, in a fixed number of
     * reads. A page that is gone or can't be read keeps its number.
     *
     * @param  list<int> $pageIds
     * @return array<int, array{name: string, url: string|null}>
     */
    public static function forStaff(array $pageIds): array
    {
        $out = [];
        foreach ($pageIds as $pageId) {
            $out[$pageId] = ['name' => '#' . $pageId, 'url' => null];
        }

        try {
            $pages = PageDiscoveryRepository::findSubjectPagesOrFail($pageIds);
        } catch (RepositoryReadFailure $e) {
            return $out; // the repository logged it
        }

        $rows = ValidatorRepository::findCardRowsByPageIds(array_keys($pages));
        foreach ($pages as $pageId => $page) {
            $row = $rows[$pageId][0] ?? null;
            $out[$pageId] = [
                'name' => $row === null
                    ? $page->post_title
                    : ValidatorDisplayName::shown($row->moniker, $row->operator_address, $page->post_title),
                'url'  => FrontendRedirect::defaultReturn(CardUrlMap::frontendUrl('validator', $page->post_name)),
            ];
        }

        return $out;
    }
}
