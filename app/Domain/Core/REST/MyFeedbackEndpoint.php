<?php
/**
 * MyFeedbackEndpoint: `POST /bcc/v1/me/feedback`, what a signed-in member tells
 * the team. FeedbackService checks, limits and saves.
 *
 * The answer repeats nothing of the message. A suspended member is refused by
 * SuspendedWriteGate, as on every write that is not on its list.
 *
 * @package BCC\Trust\Core\REST
 */

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Services\FeedbackMailer;
use BCC\Trust\Core\Services\FeedbackService;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MyFeedbackEndpoint
{
    private const FIELDS = ['kind', 'message', 'follow_up', 'may_message', 'client_key', 'context'];

    public static function register(): void
    {
        register_rest_route('bcc/v1', '/me/feedback', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'create'],
            // The service answers 401, in the shape of the other /me routes.
            // No `args`: WordPress would refuse a context value it can't
            // read, and those must never refuse the message.
            'permission_callback' => '__return_true',
        ]);
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public static function create(WP_REST_Request $request): WP_REST_Response
    {
        $input = [];
        foreach (self::FIELDS as $field) {
            $input[$field] = $request->get_param($field);
        }

        $repository = new FeedbackRepository();
        $result     = (new FeedbackService($repository, new FeedbackMailer($repository)))
            ->submit(get_current_user_id(), $input);

        $response = isset($result['error']) ? ApiResponse::fromServiceError($result) : ApiResponse::ok($result, 201);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
