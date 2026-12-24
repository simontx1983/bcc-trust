<?php
/**
 * Watch-batch body hydration for the §F3 feed brain.
 *
 * Extracted verbatim from FeedRankingService (Phase 3.2 split): the
 * per-kind `watch_batch` body loader. FeedRankingService remains the
 * orchestrator — it buckets feed items by post_kind and delegates the
 * sidecar reads here.
 *
 * @package BCC\Trust\Core\Services\Feed
 */

namespace BCC\Trust\Core\Services\Feed;

use BCC\Trust\Core\Repositories\WatchBatchRepository;
use BCC\Trust\Core\Repositories\WatchMetaRepository;
use BCC\Trust\Core\Repositories\WatchingRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class WatchBatchBodyHydrator
{
    /**
     * Only the first repository is used. The other two parameters stay until
     * Plugin::watchBatchBodyHydrator() stops passing them.
     *
     * @phpstan-ignore constructor.unusedParameter, constructor.unusedParameter
     */
    public function __construct(
        private readonly WatchBatchRepository $watchBatchRepo,
        ?WatchMetaRepository $watchMetaRepo = null,
        ?WatchingRepository $watchingRepo = null
    ) {
    }

    /**
     * Bulk-load watch_batch bodies: how many cards, and how many beyond the
     * first three. Returns map keyed by bcc_watch_batches.id.
     *
     * ⚠ NEVER WHICH CARDS. The post says "Started watching N cards"; the
     * watched accounts belong to the member's watchlist, which has its own
     * route and its own switch.
     *
     * Frozen-history rule (§C3): both numbers come from the
     * bcc_watch_batches snapshot taken at emit time, NOT a live COUNT(*) on
     * bcc_watch_meta — subsequent unwatches don't shift them.
     *
     * @param list<int> $batchRowIds
     * @return array<int, array{card_count: int, more_count: int}>
     */
    public function loadWatchBatchBodies(array $batchRowIds): array
    {
        if ($batchRowIds === []) {
            return [];
        }

        $bodies = [];
        foreach ($this->watchBatchRepo->findManyByIds($batchRowIds) as $internalId => $batch) {
            $bodies[$internalId] = [
                'card_count' => (int) $batch->card_count,
                'more_count' => (int) $batch->more_count,
            ];
        }

        return $bodies;
    }
}
