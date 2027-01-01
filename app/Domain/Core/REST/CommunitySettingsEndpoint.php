<?php
/**
 * Staff edit an ordinary community. Site administrators only.
 *
 *   GET    /bcc/v1/me/groups/{id}/settings — the form's values, full description
 *   PATCH  /bcc/v1/me/groups/{id}/settings — `name`, `description`, `privacy`; each optional
 *   DELETE /bcc/v1/me/groups/{id}/cover    — take the cover picture down
 *
 * Gated as the /admin/ routes are: BearerAuth::requireAdmin() as the
 * permission_callback, and the same check again in every handler (gate()),
 * which answers in the BCC envelope and also refuses a suspended account, or
 * says "try again" when that can't be read. SuspendedWriteGate does the same
 * for every write; here it covers the read too. The service checks once more.
 * Every response is `no-store`.
 *
 * Refusals carry `error.data.reason`, and `field` / `rule` for a value that
 * can't be used. The rules live in CommunitySettingsService.
 *
 * @package BCC\Trust\Core\REST
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Security\SuspendedWriteGate;
use BCC\Trust\Core\Services\CommunitySettingsService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BearerAuth;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class CommunitySettingsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public static function register(): void
    {
        $instance = new self();
        $id       = ['id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint']];

        // The PATCH fields are not declared: a wrong type would then answer
        // `rest_invalid_param`, without this route's reason and field.
        register_rest_route(self::ROUTE_NAMESPACE, '/me/groups/(?P<id>\d+)/settings', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'getSettings'],
                'permission_callback' => [BearerAuth::class, 'requireAdmin'],
                'args'                => $id,
            ],
            [
                'methods'             => 'PATCH',
                'callback'            => [$instance, 'patchSettings'],
                'permission_callback' => [BearerAuth::class, 'requireAdmin'],
                'args'                => $id,
            ],
        ]);

        register_rest_route(self::ROUTE_NAMESPACE, '/me/groups/(?P<id>\d+)/cover', [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => [$instance, 'deleteCover'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
            'args'                => $id,
        ]);
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function getSettings(WP_REST_Request $request): WP_REST_Response
    {
        return self::gate('read', 60) ?? AdminCommunityOwnersEndpoint::respond(
            (new CommunitySettingsService())->settings(get_current_user_id(), (int) $request->get_param('id'))
        );
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function patchSettings(WP_REST_Request $request): WP_REST_Response
    {
        return self::gate('write', 20) ?? AdminCommunityOwnersEndpoint::respond(
            (new CommunitySettingsService())->edit(get_current_user_id(), (int) $request->get_param('id'), [
                'name'        => $request->get_param('name'),
                'description' => $request->get_param('description'),
                'privacy'     => $request->get_param('privacy'),
            ])
        );
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function deleteCover(WP_REST_Request $request): WP_REST_Response
    {
        return self::gate('write', 20) ?? AdminCommunityOwnersEndpoint::respond(
            (new CommunitySettingsService())->removeCover(get_current_user_id(), (int) $request->get_param('id'))
        );
    }

    /** Signed in, a site administrator, within the limit per minute, known not to be suspended. Null = go on. */
    private static function gate(string $bucket, int $perMinute): ?WP_REST_Response
    {
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return self::refuse('bcc_unauthorized', 'Sign in required.', 401);
        }
        if (!BearerAuth::requireAdmin()) {
            return self::refuse('bcc_forbidden', 'Admin access required.', 403);
        }
        if (!Throttle::allow('community_settings_' . $bucket . ':' . $userId, $perMinute, 60)) {
            return self::refuse('bcc_rate_limited', 'Too many requests.', 429); // Envelope adds Retry-After
        }

        $refusal = SuspendedWriteGate::refusalFor($userId);

        return $refusal === null ? null : self::noStore($refusal);
    }

    private static function refuse(string $code, string $message, int $status): WP_REST_Response
    {
        return self::noStore(ApiResponse::error($code, $message, $status));
    }

    private static function noStore(WP_REST_Response $response): WP_REST_Response
    {
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
