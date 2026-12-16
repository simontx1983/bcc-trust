<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

use BCC\Trust\Core\Services\Feed\RepostEngagementSource;

/**
 * A {@see RepostEngagementSource} for tests that exercise FeedRankingService
 * and are not about reposts: no item is a repost, every count is zero. It
 * keeps those tests off the database, which the real source reads.
 */
final class NoRepostsSource implements RepostEngagementSource
{
    public function linksFor(array $actIds): ?array
    {
        return [];
    }

    public function repostCountsFor(array $rootActIds): ?array
    {
        return array_fill_keys($rootActIds, 0);
    }

    public function quoteCountsFor(array $rootActIds): ?array
    {
        return array_fill_keys($rootActIds, 0);
    }

    public function viewerRepostedFor(array $rootActIds, int $viewerId): ?array
    {
        return [];
    }

    public function repostableFor(array $actIds, int $viewerId): ?array
    {
        return array_fill_keys($actIds, false);
    }
}
