<?php

namespace BCC\Trust\Core\Services\Feed;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The repost facts {@see RepostReadSide} needs for one feed page, as four
 * BATCHED reads. A seam so the stage's rules can be tested without a
 * database; the one production implementation is
 * {@see PostEngagementRepostSource}.
 *
 * Every method answers null when the read could not be trusted, never an
 * empty answer: "nobody reposted" and "could not read" are different
 * statements and the stage treats them differently.
 */
interface RepostEngagementSource
{
    /**
     * Which of these activities ARE reposts, and of what.
     *
     * @param list<int> $actIds
     * @return array<int, array{root: int, plain: bool}>|null act_id => link
     */
    public function linksFor(array $actIds): ?array;

    /**
     * Distinct members with a PLAIN repost of each root.
     *
     * @param list<int> $rootActIds
     * @return array<int, int>|null
     */
    public function repostCountsFor(array $rootActIds): ?array;

    /**
     * Quote posts of each root (a raw total).
     *
     * @param list<int> $rootActIds
     * @return array<int, int>|null
     */
    public function quoteCountsFor(array $rootActIds): ?array;

    /**
     * The roots this member has PLAIN-reposted.
     *
     * @param list<int> $rootActIds
     * @return array<int, true>|null
     */
    public function viewerRepostedFor(array $rootActIds, int $viewerId): ?array;
}
