<?php
/**
 * MeGreetingEndpoint — what Home shows of the viewer themselves.
 *
 *   GET /wp-json/bcc/v1/me/greeting
 *     → { me, today, comparison }
 *
 * Home needs the post box's picture, name, tier and rank, and the greeting
 * line above it. It used to read the member's whole profile for that.
 *
 *   - `me`: the same object as on GET /me/badges (ViewerCardService), or null
 *     when it could not be built.
 *   - `today`, `comparison`: the two parts of the profile's `living` block the
 *     greeting uses (LivingService::greeting()); both null when they could not
 *     be read, so a failure never costs Home the post box's `me`.
 *
 * The viewer's own data: `private, no-store`, on every answer.
 *
 * Auth: required. Anonymous → 401 envelope.
 *
 * @package BCC\Trust\Core\REST
 */

namespace BCC\Trust\Core\REST;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MeGreetingEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';
    private const ROUTE_PATH      = '/me/greeting';

    public static function register(): void
    {
        register_rest_route(
            self::ROUTE_NAMESPACE,
            self::ROUTE_PATH,
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [new self(), 'get'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    public function get(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = (int) get_current_user_id();
        if ($viewerId <= 0) {
            $resp = ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
            $resp->header('Cache-Control', 'private, no-store');
            return $resp;
        }

        $resp = ApiResponse::ok(['me' => self::me($viewerId)] + self::greeting($viewerId));
        $resp->header('Cache-Control', 'private, no-store');
        return $resp;
    }

    /**
     * @return array{user_id: int, handle: string, display_name: string, avatar_url: string, reputation_tier: string|null, reputation_tier_label: string|null, rank_label: string|null}|null
     */
    private static function me(int $viewerId): ?array
    {
        try {
            return Plugin::instance()->viewerCardService()->fresh($viewerId);
        } catch (\Throwable $e) {
            Logger::warning('[MeGreetingEndpoint] viewer card unreadable; answered without it', [
                'error_class' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * @return array{
     *   today: array{reviews: int, solids_received: int, disputes_signed: int}|null,
     *   comparison: array{headline: string, kind: string, as_of: string}|null
     * }
     */
    private static function greeting(int $viewerId): array
    {
        try {
            return Plugin::instance()->livingService()->greeting($viewerId);
        } catch (\Throwable $e) {
            Logger::warning('[MeGreetingEndpoint] greeting unreadable; answered without it', [
                'error_class' => get_class($e),
            ]);

            return ['today' => null, 'comparison' => null];
        }
    }
}
