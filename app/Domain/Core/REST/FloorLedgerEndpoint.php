<?php
/**
 * Floor Ledger Endpoint — GET /bcc/v1/floor/ledger.
 *
 * The landing page's "REPUTATION LEDGER · THIS WEEK": recent review,
 * vouch and stand_behind events, server-resolved to a verb and two names.
 * All of the policy — which events qualify, and every privacy gate —
 * lives in {@see FloorLedgerService}; this file is the route, the
 * argument bounds and the cache header.
 *
 * ⚠ PUBLIC AND ANONYMOUS. `__return_true`, and the payload is built for
 * the anonymous viewer whoever asks, so a signed-in reader sees exactly
 * what a logged-out one does. That is what makes it share-cacheable, and
 * it is a property of the SERVICE — see its docblock before changing
 * anything here.
 *
 * ⚠ NO ids, NO timestamps, NO counts. The 2026-11-24 rule keeps wallet
 * verification, page claims and group joins off this surface entirely,
 * because a "recent" feed IS timing; the events that remain carry a
 * coarse `window` label instead of a per-item time.
 *
 * ⚠ A short list is returned SHORT, and the read failing returns an
 * EMPTY list with a 200 — never an error. The landing page renders its
 * hero without waiting for this and simply omits the panel below five
 * rows, so a refusal would buy nothing and a 5xx on the landing page
 * would cost a Sentry alert per crawler.
 *
 * @package BCC\Trust\Core\REST
 * @since v1.NEXT (A2 landing ledger, 2026-12-02)
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\FloorLedgerService;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class FloorLedgerEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/floor/ledger',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'ledger'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'limit' => [
                        'required'          => false,
                        'type'              => 'integer',
                        'default'           => FloorLedgerService::DEFAULT_LIMIT,
                        'minimum'           => 1,
                        'maximum'           => FloorLedgerService::MAX_LIMIT,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );
    }

    public function ledger(WP_REST_Request $request): WP_REST_Response
    {
        $limit = (int) $request->get_param('limit');
        if ($limit < 1) {
            $limit = FloorLedgerService::DEFAULT_LIMIT;
        }
        // The service clamps too; clamping here keeps the documented
        // bound true even if the arg schema is bypassed.
        $limit = max(1, min(FloorLedgerService::MAX_LIMIT, $limit));

        $plugin  = Plugin::instance();
        $service = new FloorLedgerService(
            $plugin->voteRepository(),
            $plugin->attestationRepository(),
            $plugin->userInfoRepository(),
            $plugin->reputationRepository(),
            $plugin->userMiniRepository()
        );

        $response = ApiResponse::ok($service->ledger($limit));

        // Identical for every reader by construction, so it is safe for a
        // shared cache. `s-maxage` is spelled out as well as `max-age`
        // because the CDN in front of the frontend is the cache that
        // matters here, and the service's own object-cache TTL is the
        // same 300s so the three go stale together.
        $response->header('Cache-Control', 'public, max-age=300, s-maxage=300');

        return $response;
    }
}
