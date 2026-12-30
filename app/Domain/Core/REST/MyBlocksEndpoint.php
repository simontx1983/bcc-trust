<?php
/**
 * MyBlocksEndpoint — handles /bcc/v1/me/blocks routes (§K1 Phase A).
 *
 * Routes:
 *   - GET    /me/blocks           — paginated list of blocked users
 *   - POST   /me/blocks           — body {user_id} blocks the target
 *   - DELETE /me/blocks/:user_id  — unblock the target
 *
 * Auth: required. Self-only — no admin endpoint to see-or-edit
 * another user's blocks (the audit trail is written inline here via
 * AuditLogger::log on the block/unblock state transitions).
 *
 * Self-block protection is double-layered:
 *   - the writer rejects blocker_id == blocked_id
 *   - the endpoint rejects too, with a clearer error code
 *
 * Cache: `no-store`. Mutations + per-viewer scope.
 *
 * @package BCC\Trust\Core\REST
 * @since V1 (2026-04, §K1 Phase A blocks)
 */

namespace BCC\Trust\Core\REST;

use BCC\Core\PeepSo\PeepSoBlockWriter;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MyBlocksEndpoint
{
    private const ROUTE_NAMESPACE   = 'bcc/v1';
    private const DEFAULT_PER_PAGE  = 20;
    private const MAX_PER_PAGE      = 50;

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/blocks',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$instance, 'list'],
                    'permission_callback' => '__return_true',
                    'args' => [
                        'page' => [
                            'required'          => false,
                            'type'              => 'integer',
                            'default'           => 1,
                            'minimum'           => 1,
                            'sanitize_callback' => 'absint',
                        ],
                        'per_page' => [
                            'required'          => false,
                            'type'              => 'integer',
                            'default'           => self::DEFAULT_PER_PAGE,
                            'minimum'           => 1,
                            'maximum'           => self::MAX_PER_PAGE,
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$instance, 'create'],
                    'permission_callback' => '__return_true',
                    'args' => [
                        'user_id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'minimum'           => 1,
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/blocks/(?P<user_id>\d+)',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'remove'],
                'permission_callback' => '__return_true',
                'args' => [
                    'user_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'minimum'           => 1,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        $page    = (int) $request->get_param('page');
        $perPage = (int) $request->get_param('per_page');
        if ($page < 1) {
            $page = 1;
        }
        if ($perPage < 1) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $payload = Plugin::instance()->myBlocksService()->getMyBlocks($viewerId, $page, $perPage);

        $resp = ApiResponse::ok($payload);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    public function create(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-viewer rate limit. Block is a social-graph mutation that fans
        // out into feed visibility, mention rendering, DM eligibility, etc.
        // A flood could mass-block enough users to silently dampen a
        // viewer's reach across the platform without anyone noticing.
        if (!\BCC\Core\Security\Throttle::allow('block_create:' . $viewerId, 20, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $targetId = (int) $request->get_param('user_id');
        if ($targetId <= 0) {
            return ApiResponse::error('bcc_invalid_request', 'Target user is required.', 400);
        }
        if ($targetId === $viewerId) {
            return ApiResponse::error('bcc_invalid_request', "You can't block yourself.", 400);
        }

        // ⚠ NO "does this user exist?" check, on purpose. A 404 for a
        // missing id and a 200 for a real one told any member which user
        // ids exist. Every positive id now gets the same answer: the row is
        // written ('created', then 'existing'), whether or not anyone holds
        // the id. A block on an id nobody holds affects only the blocker
        // (main agent's call, 2026-11-18), and the per-viewer throttle above
        // still bounds how many rows one member can write.
        $result = PeepSoBlockWriter::block($viewerId, $targetId);
        if ($result === 'error') {
            return ApiResponse::error('bcc_unavailable', 'Could not record the block.', 503);
        }
        if ($result === 'invalid') {
            // Defense in depth — endpoint already rejected self-blocks.
            return ApiResponse::error('bcc_invalid_request', 'Invalid block target.', 400);
        }

        // Audit only the state transition (the first successful block), not
        // the idempotent re-block — the latter is a no-op in storage and a
        // repeated log entry would inflate the trail without new information.
        if ($result === 'created') {
            AuditLogger::log('user_blocked', $targetId, [], 'user', $viewerId);
        }

        // F-29 (user decision): a block removes follows in BOTH directions,
        // with their watch sidecars; unblocking restores nothing. Run on an
        // existing block too, so a block that predates this change is
        // cleaned up on the next attempt. The block itself is already
        // recorded, so a failure here is logged, never surfaced as a failed
        // block.
        try {
            Plugin::instance()->watchingService()->severFollowsBetween($viewerId, $targetId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] block: removing follows failed', [
                'viewer_id' => $viewerId,
                'target_id' => $targetId,
                'error'     => $e->getMessage(),
            ]);
        }

        $resp = ApiResponse::ok([
            'ok'      => true,
            'user_id' => $targetId,
            // 'created' on first block, 'existing' on idempotent retry —
            // frontend can vary the toast copy ("Blocked" vs "Already blocked").
            'state'   => $result,
        ]);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

    public function remove(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        if (!\BCC\Core\Security\Throttle::allow('block_remove:' . $viewerId, 20, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $targetId = (int) $request->get_param('user_id');
        if ($targetId <= 0) {
            return ApiResponse::error('bcc_invalid_request', 'Target user is required.', 400);
        }

        // null = the delete failed, so the block may still stand. Saying
        // "unblocked" then would leave the member with a block they think
        // is gone.
        $deleted = PeepSoBlockWriter::unblock($viewerId, $targetId);
        if ($deleted === null) {
            return ApiResponse::error('bcc_unavailable', 'Could not remove the block.', 503);
        }

        // Audit only the state transition (an actual row deletion); a
        // double-tap unblock against a no-longer-existing row yields
        // $deleted = false and gets no log line.
        if ($deleted) {
            AuditLogger::log('user_unblocked', $targetId, [], 'user', $viewerId);
        }

        // Idempotent: returning ok=true even when no row existed lets a
        // double-tap unblock succeed without confusing the UI.
        $resp = ApiResponse::ok([
            'ok'      => true,
            'user_id' => $targetId,
            'removed' => $deleted,
        ]);
        $resp->header('Cache-Control', 'no-store');
        return $resp;
    }

}
