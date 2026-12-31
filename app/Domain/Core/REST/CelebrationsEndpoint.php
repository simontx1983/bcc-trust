<?php
/**
 * Celebrations Endpoint — handles /bcc/v1/me/celebrations/* routes.
 *
 * Routes:
 *   - GET  /me/celebrations/pending   — read the pending Heavy
 *                                       celebration (rank-up, etc.).
 *                                       GET /me/badges carries the same
 *                                       `celebration`; this route stays
 *                                       for clients that still ask here
 *   - POST /me/celebrations/consume   — clear the stash after the
 *                                       toast renders
 *
 * Both routes are auth-required; auth is checked inside the handler so
 * unauthenticated calls return the canonical envelope. Cache:
 * `private, no-store` on both — per-viewer state that changes on
 * consume.
 *
 * Why two routes (read + consume) vs. a single read-and-clear:
 *   - Render-and-consume races: the frontend mounts the toast, fires
 *     the animation, THEN calls consume. If the user's tab crashes
 *     mid-animation, the celebration survives to the next session.
 *   - Read failures shouldn't drop celebrations: a 500 on the GET
 *     would otherwise eat the celebration silently.
 *
 * The stash is single-slot per §O1.2 — a second celebration that
 * lands before consume overwrites the first. Acceptable: rank-ups
 * are rare, and stacking Heavy moments would dilute them.
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-04, §O1.2)
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\CelebrationStash;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class CelebrationsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/celebrations/pending',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'pending'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/celebrations/consume',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'consume'],
                'permission_callback' => '__return_true',
                'args' => [
                    'id' => [
                        'required'          => false,
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );
    }

    public function pending(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $response = ApiResponse::ok(['celebration' => CelebrationStash::peek($viewerId)]);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public function consume(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $viewerId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        // Idempotent — `clear` returns false when nothing was stashed,
        // but that's still a 200 from the caller's perspective. The
        // contract is "after this call, the shown celebration is not
        // pending". With an `id` only that one is cleared; without one,
        // whatever is pending is.
        $id = $request->get_param('id');
        CelebrationStash::clear($viewerId, is_string($id) && $id !== '' ? $id : null);

        $response = ApiResponse::ok(['ok' => true]);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }
}
