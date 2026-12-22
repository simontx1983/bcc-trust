<?php

namespace BCC\Trust\Core\Services\Feed;

use BCC\Trust\Core\Repositories\PostEngagementRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The production {@see RepostEngagementSource}: each method is the matching
 * batched read on {@see PostEngagementRepository}, nothing more.
 */
final class PostEngagementRepostSource implements RepostEngagementSource
{
    public function linksFor(array $actIds): ?array
    {
        return PostEngagementRepository::repostLinksFor($actIds);
    }

    public function repostCountsFor(array $rootActIds): ?array
    {
        return PostEngagementRepository::repostCountsFor($rootActIds);
    }

    public function quoteCountsFor(array $rootActIds): ?array
    {
        return PostEngagementRepository::quoteCountsFor($rootActIds);
    }

    public function viewerRepostedFor(array $rootActIds, int $viewerId): ?array
    {
        return PostEngagementRepository::viewerRepostedRootsFor($rootActIds, $viewerId);
    }

    public function repostableFor(array $actIds, int $viewerId): ?array
    {
        return RepostAffordanceResolver::allowedFor($actIds, $viewerId);
    }
}
