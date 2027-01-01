<?php
/**
 * POST /bcc/v1/posts/views — the F-324 reach beacon, several posts at once.
 *
 * Sent by the client for the posts that were actually on a reader's screen,
 * which is why reach is measured here rather than at feed delivery: counting
 * delivery would count posts that scrolled past unseen and make "views" a
 * function of page size.
 *
 *     views[feed][]=4821&views[feed][]=4822&views[tag][]=4790
 *
 * or the same as JSON. Form fields need no extra browser check (preflight)
 * from a signed-out reader.
 *
 * ⚠⚠ A WELL-FORMED REQUEST ALWAYS GETS 204, whatever happened inside. It is
 * not a query interface: a caller who could tell "counted" from "no such
 * post" from "that's your own post" could ask which posts exist and who wrote
 * them. A malformed one (no post, more than 50, an unknown place, an id that
 * is no number) is 400, which says nothing about any post.
 *
 * Anonymous is allowed on purpose, as signed-out views count, so there is no
 * auth gate, only a throttle. ⛔ Nothing about the reader is kept
 * ({@see PostViewRecorder}).
 *
 * @package BCC\Trust\Core\REST
 * @since F-324 post analytics V1 (2026-11-12)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Repositories\PostReachRepository;
use BCC\Trust\Core\Services\PostViewRecorder;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class PostViewBeaconEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    private const ROUTE_PATH      = '/posts/views';

    /**
     * Requests in the window: per member, or per network when signed out.
     * The client sends at most one every 30 seconds (10 in this window). A
     * network gets more, because several readers can share it. Repeats are not
     * recognised, so this is also the most one member can add to a post.
     *
     * ⛔ The key names no post, and must never do so: it would then say who
     * read what.
     */
    private const MEMBER_LIMIT  = 12;
    private const NETWORK_LIMIT = 30;
    private const RATE_WINDOW   = 300;

    public static function register(): void
    {
        register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE_PATH, [
            'methods'  => WP_REST_Server::CREATABLE,
            'callback' => [new self(), 'handle'],
            // Anonymous permitted: signed-out views count.
            'permission_callback' => '__return_true',
            'args'                => [
                'views' => [
                    'required'          => true,
                    'validate_callback' => static fn ($value): bool => self::parse($value) !== null,
                ],
            ],
        ]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $views    = self::parse($request->get_param('views'));
        $viewerId = get_current_user_id();
        $limit    = $viewerId > 0 ? self::MEMBER_LIMIT : self::NETWORK_LIMIT;

        if ($views !== null
            && PostViewRecorder::enabled()
            // ⚠ Over the limit is still 204, not 429: the client has nothing
            // useful to do with a refusal, the views are simply lost.
            && \BCC\Core\Security\Throttle::allow('post_views', $limit, self::RATE_WINDOW)
        ) {
            PostViewRecorder::record($views, $viewerId);
        }

        // `private, no-store`: an intermediary must not keep this answer.
        $response = new WP_REST_Response(null, 204);
        $response->header('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * The posts of a request by place, or null when it is malformed. An id
     * comes as a number (JSON) or as digits (a form field).
     *
     * @return array<string, list<int>>|null
     */
    private static function parse(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $views = [];
        $posts = [];
        foreach ($raw as $source => $ids) {
            if (!is_string($source) || !in_array($source, PostReachRepository::SOURCES, true) || !is_array($ids)) {
                return null;
            }
            foreach ($ids as $id) {
                $actId = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
                if ($actId <= 0) {
                    return null;
                }
                $views[$source][] = $actId;
                $posts[$actId]    = true;
                if (count($posts) > PostViewRecorder::MAX_POSTS) {
                    return null;
                }
            }
        }

        return $views === [] ? null : $views;
    }
}
