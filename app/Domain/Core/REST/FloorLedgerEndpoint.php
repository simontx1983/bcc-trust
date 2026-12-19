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
                        'required' => false,
                        'type'     => 'integer',
                        'default'  => FloorLedgerService::DEFAULT_LIMIT,
                        'minimum'  => 1,
                        'maximum'  => FloorLedgerService::MAX_LIMIT,
                        // ⚠⚠ `validate_callback` IS WHAT MAKES THE THREE
                        // LINES ABOVE DO ANYTHING. register_rest_route()
                        // attaches no default validator, and
                        // has_valid_params() calls only one that is set, so
                        // a `minimum`/`maximum` with no callback of its own
                        // validates NOTHING — it merely implies a check
                        // that does not run. The same trap is written up at
                        // CardsListEndpoint::register()'s `q` arg.
                        //
                        // Without it `absint` ran on the raw value and the
                        // service's clamp absorbed the rest: ?limit=999
                        // answered 200 with 20 items, -3 answered 3, and
                        // `abc` answered 8 — while the contract said each
                        // was a 400. Found in review of #942.
                        'validate_callback' => 'rest_validate_request_arg',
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
        // matters here. Both are BUILT from the service's object-cache TTL
        // (60s today, so `public, max-age=60, s-maxage=60`), so the three
        // go stale together and cannot drift apart; see
        // FloorLedgerService::CACHE_TTL for why 60.
        $response->header('Cache-Control', sprintf(
            'public, max-age=%d, s-maxage=%d',
            FloorLedgerService::CACHE_TTL,
            FloorLedgerService::CACHE_TTL
        ));

        return $response;
    }
}
