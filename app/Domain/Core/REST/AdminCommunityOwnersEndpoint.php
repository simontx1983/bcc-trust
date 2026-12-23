<?php
/**
 * Communities without an owner. Site administrators only.
 *
 *   GET  /bcc/v1/admin/communities/without-owner — the list, by cursor
 *   POST /bcc/v1/admin/communities/{id}/owner    — appoint an owner
 *                                                  (`user_id`; re-asks `current_password`)
 *
 * Gated as AdminHallsEndpoint is: BearerAuth::requireAdmin() as the
 * permission_callback, and the same check again in both handlers
 * (adminGate()), which also answers in the BCC envelope. Every response is
 * `no-store`. A 400, 409 or 403 refusal carries `error.data.reason`: admin
 * UIs key their copy on the code and `data`, never on the message. The rules
 * live in CommunityOwnerAppointmentService.
 *
 * @package BCC\Trust\Core\REST
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Services\CommunityOwnerAppointmentService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\BoundedIntParam;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminCommunityOwnersEndpoint
{
    private const ROUTE_NAMESPACE   = 'bcc/v1';
    private const DEFAULT_PAGE_SIZE = 20;

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(self::ROUTE_NAMESPACE, '/admin/communities/without-owner', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$instance, 'list'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
            'args'                => [
                'cursor'    => ['type' => 'integer', 'default' => 0, 'minimum' => 0, 'sanitize_callback' => 'absint'],
                'page_size' => ['type' => 'integer', 'default' => self::DEFAULT_PAGE_SIZE, 'minimum' => 1, 'maximum' => CommunityOwnerAppointmentService::MAX_PAGE_SIZE, 'sanitize_callback' => 'absint'],
            ],
        ]);

        // `current_password` is not declared: a password is never sanitized,
        // it is checked exactly as typed. `user_id` is kept as sent and judged
        // in appoint(): `absint` would turn -7 into member 7.
        register_rest_route(self::ROUTE_NAMESPACE, '/admin/communities/(?P<id>\d+)/owner', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$instance, 'appoint'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
            'args'                => [
                'id'      => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
                'user_id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => [BoundedIntParam::class, 'keepScalar']],
            ],
        ]);
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function list(WP_REST_Request $request): WP_REST_Response
    {
        return self::adminGate() ?? self::respond((new CommunityOwnerAppointmentService())->withoutOwner(
            (int) $request->get_param('cursor'),
            (int) ($request->get_param('page_size') ?: self::DEFAULT_PAGE_SIZE)
        ));
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function appoint(WP_REST_Request $request): WP_REST_Response
    {
        $gateError = self::adminGate();
        if ($gateError !== null) {
            return $gateError;
        }
        $userId = BoundedIntParam::parse($request->get_param('user_id'), 1, null);
        if ($userId === null) {
            return self::respond(['error' => 'bcc_invalid_request', 'message' => 'user_id must be a member.', 'data' => ['reason' => 'invalid_value', 'field' => 'user_id', 'rule' => 'format']]);
        }

        return self::respond((new CommunityOwnerAppointmentService())->appoint((int) $request->get_param('id'), $userId, $request, get_current_user_id()));
    }

    /**
     * A service result as a response: 200, or the refusal in the envelope. A
     * rate-limited one also carries `Retry-After`. Public, so the mapping is
     * tested on its own.
     *
     * @param array<string, mixed> $result
     */
    public static function respond(array $result): WP_REST_Response
    {
        if (!isset($result['error'])) {
            return self::noStore(ApiResponse::ok($result));
        }
        $code     = (string) $result['error'];
        $data     = is_array($result['data'] ?? null) ? $result['data'] : [];
        $response = ApiResponse::error($code, (string) ($result['message'] ?? ''), match ($code) {
            'bcc_invalid_request'                 => 400,
            'bcc_forbidden', 'bcc_step_up_failed' => 403,
            'bcc_not_found'                       => 404,
            'bcc_conflict'                        => 409,
            'bcc_rate_limited'                    => 429,
            default                               => 503,
        }, $data);
        if ($code === 'bcc_rate_limited') {
            $response->header('Retry-After', (string) (int) ($data['retry_after'] ?? 60));
        }

        return self::noStore($response);
    }

    private static function adminGate(): ?WP_REST_Response
    {
        if (get_current_user_id() <= 0) {
            return self::noStore(ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401));
        }
        if (!BearerAuth::requireAdmin()) {
            return self::noStore(ApiResponse::error('bcc_forbidden', 'Admin access required.', 403));
        }

        return null;
    }

    private static function noStore(WP_REST_Response $response): WP_REST_Response
    {
        $response->header('Cache-Control', 'no-store');
        return $response;
    }
}
