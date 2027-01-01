<?php

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Repositories\BlockedFileRepository;
use BCC\Trust\Core\Repositories\RemovalRequestLogRepository;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Services\PictureBlockService;
use BCC\Trust\Core\Services\RemovalRequestDesk;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\RequestPeople;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The staff page for removal requests:
 *
 *   GET  /bcc/v1/admin/removal-requests       the open or the closed ones
 *   GET  /bcc/v1/admin/removal-requests/:id   one of them, with what was typed
 *   POST /bcc/v1/admin/removal-requests/:id   do something with it
 *
 * Only for {@see RequestPeople}. For everybody else, other administrators
 * too, these routes answer "not found".
 */
final class RemovalRequestDeskEndpoint
{
    private const ROUTE = '/admin/removal-requests';

    public static function register(): void
    {
        $id = ['id' => ['required' => true, 'type' => 'integer', 'minimum' => 1]];

        register_rest_route('bcc/v1', self::ROUTE, [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'page'],
            'permission_callback' => [self::class, 'mayOpen'],
            'args'                => [
                'state' => ['type' => 'string', 'enum' => ['open', 'closed'], 'default' => 'open'],
                'page'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 1],
            ],
        ]);
        register_rest_route('bcc/v1', self::ROUTE . '/(?P<id>\d+)', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [self::class, 'one'],
                'permission_callback' => [self::class, 'mayOpen'],
                'args'                => $id,
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [self::class, 'act'],
                'permission_callback' => [self::class, 'mayOpen'],
                'args'                => $id + ['action' => ['required' => true, 'type' => 'string', 'enum' => RemovalRequestDesk::ACTIONS]],
            ],
        ]);
    }

    public static function mayOpen(): true|WP_Error
    {
        return in_array(get_current_user_id(), RequestPeople::ids(), true)
            ? true
            : new WP_Error('bcc_not_found', 'Not found.', ['status' => 404]);
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public static function page(WP_REST_Request $request): WP_REST_Response
    {
        return self::answer(self::desk()->page($request->get_param('state') !== 'closed', (int) $request->get_param('page')));
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public static function one(WP_REST_Request $request): WP_REST_Response
    {
        return self::answer(self::desk()->open((int) $request->get_param('id'), get_current_user_id()));
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public static function act(WP_REST_Request $request): WP_REST_Response
    {
        $input = [];
        foreach (['address', 'block', 'outcome', 'reason'] as $field) {
            $input[$field] = $request->get_param($field);
        }

        return self::answer(self::desk()->act((int) $request->get_param('id'), get_current_user_id(), (string) $request->get_param('action'), $input));
    }

    private static function desk(): RemovalRequestDesk
    {
        return new RemovalRequestDesk(new RemovalRequestRepository(), new RemovalRequestLogRepository(), new BlockedFileRepository(), PictureBlockService::onThisServer());
    }

    /** @param array<string, mixed> $result */
    private static function answer(array $result): WP_REST_Response
    {
        $response = isset($result['error']) ? ApiResponse::fromServiceError($result) : ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
