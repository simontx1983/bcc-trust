<?php
/**
 * Stubs for GroupsDiscoveryCacheHeadersTest (F-666).
 *
 * ⚠⚠ SUBPROCESS-ONLY, for the same reason as halls-cache-stubs.php, which
 * this file loads for the REST request/response doubles, the
 * `get_current_user_id()` shadow inside `BCC\Trust\Core\REST` and the
 * envelope's support functions. It adds the one bcc-core read
 * `GroupsDiscoveryEndpoint::getList()` makes before it can answer: the
 * browsable group ids. The double answers none, so the route reaches its
 * `respond()` — where the cache headers are set — with an empty list,
 * without the context resolver, the heat service and the card builder a
 * populated list would need.
 *
 * Fixture ($GLOBALS['__bcc_halls_cache'], shared with the halls tests):
 *   viewer_id => int                          what get_current_user_id() returns
 *   browsable => list<array{int, string}>     (limit, name query) pairs the
 *                                             repository was asked for
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/halls-cache-stubs.php';
}

namespace BCC\Core\Repositories {
    if (!\class_exists(__NAMESPACE__ . '\PeepSoGroupRepository', false)) {
        final class PeepSoGroupRepository
        {
            /** @return list<int> */
            public static function listBrowsableGroupIds(int $limit = 500, string $nameQuery = ''): array
            {
                $GLOBALS['__bcc_halls_cache']['browsable'][] = [$limit, $nameQuery];

                return [];
            }
        }
    }
}
