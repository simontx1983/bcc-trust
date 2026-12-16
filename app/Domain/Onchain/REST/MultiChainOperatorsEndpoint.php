<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\REST;

use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Onchain\Services\MultiChainOperators;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * GET /bcc/v1/validators/multi-chain-operators
 *
 * A public read for the homepage's "On several chains": a few operators,
 * each with a link to its validator page on every chain it runs on.
 *
 * Anonymous, the same for every caller, nothing viewer-specific, so a shared
 * cache may keep it for an hour. No score and no ranking is sent: it is a
 * list of facts. A failed read answers an error and NEVER an empty list, so
 * the homepage leaves the section out rather than showing "nobody".
 *
 * No per-caller throttle: the answer is a cached transient, and a throttle
 * keyed on the caller would put every signed-out server render (one shared
 * address) in one bucket.
 */
final class MultiChainOperatorsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/validators/multi-chain-operators',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'handle'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $operators = MultiChainOperators::list();
        if ($operators === null) {
            $response = ApiResponse::error('bcc_unavailable', 'The requested information could not be read. Try again.', 503);
            $response->header('Cache-Control', 'no-store');
            return $response;
        }

        $response = ApiResponse::ok(['items' => $operators]);
        $response->header('Cache-Control', 'public, max-age=3600');

        return $response;
    }
}
