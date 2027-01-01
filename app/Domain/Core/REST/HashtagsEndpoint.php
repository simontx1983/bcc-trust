<?php
/**
 * Hashtags Endpoints — handles /bcc/v1/hashtags/* routes.
 *
 * Routes registered:
 *   - GET /hashtags/trending — most-used hashtags (non-personalized)
 *
 * Read-only projection over PeepSo's own `peepso_hashtags` counter
 * table via bcc-core's PeepSoHashtagRepository. We do NOT maintain a
 * parallel BCC tag counter (§11) — PeepSo owns the write path and the
 * `ht_count` accounting.
 *
 * Counts (F-168): `count` is the number of posts ANYONE can see carrying
 * the tag, not PeepSo's raw `ht_count` (which also counts closed/secret
 * group, members-only, private and private-profile posts). A tag used only
 * in hidden posts is not listed. Nor is what a signed-out reader's feeds
 * leave out counted: bcc-core asks this endpoint for that
 * (leftOutOfTheFeeds()). bcc-core recounts its top 50 candidates and caches
 * the ranking for 10 minutes, plus 5 while another request recounts; see
 * PeepSoHashtagRepository::getTrendingPubliclyVisible().
 *
 * When the count follows: a post hidden by staff, a suspension, a PeepSo ban
 * (set or lifted) and the staff list drop the ranking, so the next request
 * counts again. A member hiding or showing their profile, an author whose
 * reach becomes limited, and a ban whose end date passes follow with the next
 * recount, up to 15 minutes later. In every case the answer itself may be
 * cached for 5 minutes more.
 *
 * Cache policy: the trending list is identical for every viewer (no
 * per-viewer state), so it carries a public, short-TTL shared cache. With no
 * ranking to show and none counted (another request is counting, or a list
 * could not be read) the answer is a 503, and an empty list is `no-store`: a
 * shared copy must not hold either for minutes.
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-06, trending-hashtags surface)
 */

namespace BCC\Trust\Core\REST;

use BCC\Core\Repositories\PeepSoHashtagRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\PublicExclusionRepository;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\FeedUnavailable;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class HashtagsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    private const DEFAULT_LIMIT   = 8;
    private const MAX_LIMIT       = 20;

    /**
     * Held by the one request that counts, and released when it is done; the
     * TTL is for a request that dies. The others get the last ranking while
     * that may still be shown, else a 503.
     */
    private const COUNT_LOCK       = 'trending_count';
    private const COUNT_LOCK_GROUP = 'bcc_trust:hashtags';
    private const COUNT_LOCK_TTL   = 30;

    public static function register(): void
    {
        $instance = new self();

        // GET /hashtags/trending — public, non-personalized.
        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/hashtags/trending',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'trending'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'limit' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => self::DEFAULT_LIMIT,
                        'minimum'           => 1,
                        'maximum'           => self::MAX_LIMIT,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );
    }

    public function trending(WP_REST_Request $request): WP_REST_Response
    {
        $limit = (int) $request->get_param('limit');
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }
        // Repository clamps to [1,20] defensively too; clamp here so the
        // doc'd contract bound holds even if the arg schema is bypassed.
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        // bcc-core calls this only when it counts, never for a stored ranking.
        $locked  = false;
        $counted = true;
        $leftOut = static function () use (&$locked, &$counted): ?array {
            $locked = wp_cache_add(self::COUNT_LOCK, 1, self::COUNT_LOCK_GROUP, self::COUNT_LOCK_TTL);
            // A refused add with no lock there is a cache that took nothing,
            // not another request: count.
            $busy    = !$locked && wp_cache_get(self::COUNT_LOCK, self::COUNT_LOCK_GROUP, true) !== false;
            $lists   = $busy ? null : self::leftOutOfTheFeeds();
            $counted = $lists !== null;

            return $lists;
        };
        try {
            $rows = PeepSoHashtagRepository::getTrendingPubliclyVisible($limit, $leftOut);
        } finally {
            if ($locked) {
                wp_cache_delete(self::COUNT_LOCK, self::COUNT_LOCK_GROUP);
            }
        }
        if ($rows === [] && !$counted) {
            return FeedUnavailable::response('Trending hashtags are temporarily unavailable. Please try again.');
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                // PeepSo stores ht_name bare, but strip a defensive leading
                // '#' in case a row was ever written with one.
                'tag'   => ltrim((string) $row->ht_name, '#'),
                'count' => (int) $row->ht_count,
            ];
        }

        $response = ApiResponse::ok(['items' => $items]);
        // Non-personalized — safe to share-cache for a few minutes.
        $response->header('Cache-Control', $items === [] ? 'no-store' : 'public, max-age=300');

        return $response;
    }

    /**
     * What the feeds leave out for a signed-out reader, for bcc-core's
     * recount, each list from the source the feeds read:
     *   - the hidden posts and the limited-reach authors (what
     *     FeedRankingService::viewerExclusions() holds for viewer 0, who
     *     blocks nobody);
     *   - every member suspended by BCC or banned in PeepSo (the rule of the
     *     feeds' suspension filter);
     *   - the accounts staff keep off public surfaces, as the signed-out home
     *     feed does (FeedRankingService::buildHotFeed()).
     *
     * Null when any of them could not be read: bcc-core then keeps the
     * ranking it has. So each is asked for with the read that says so. The
     * feeds may serve the last list that was read, but a ranking counted with
     * that would be stored as a fresh one.
     *
     * All four are read from the database for this call. The hidden and the
     * limited-reach list are cached, so those are asked for fresh; the other
     * two are never cached.
     *
     * @return array{author_ids: list<int>, activity_ids: list<int>}|null
     */
    private static function leftOutOfTheFeeds(): ?array
    {
        $plugin = Plugin::instance();
        $hidden = $plugin->hiddenActivityRepository()->allHiddenIdsOrUnknown(fresh: true);
        if ($hidden === null) {
            return null;
        }
        $limited = $plugin->reputationRepository()->cautionAndRiskyUserIdsOrUnknown(fresh: true);
        if ($limited === null) {
            return null;
        }
        $suspended = $plugin->userInfoRepository()->allSuspendedOrUnknown();
        if ($suspended === null) {
            return null;
        }
        $offPublic = PublicExclusionRepository::excludedAuthorIds();
        if ($offPublic === null) {
            return null;
        }

        return [
            'author_ids'   => array_values(array_unique([...$limited, ...$suspended, ...$offPublic])),
            'activity_ids' => $hidden,
        ];
    }
}
