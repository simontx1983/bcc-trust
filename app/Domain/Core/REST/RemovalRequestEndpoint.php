<?php

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Services\PictureBlockService;
use BCC\Trust\Core\Services\RemovalRequestMailer;
use BCC\Trust\Core\Services\RemovalRequestService;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `POST /bcc/v1/removal-requests`: ask for a picture to be removed.
 *
 * Open to everybody, signed in or not. The website sends it without a session,
 * so no rule about a member's account stands in the way, and nothing here asks
 * who is signed in.
 */
final class RemovalRequestEndpoint
{
    private const FIELDS = ['kind', 'place', 'words', 'contact', 'name', 'good_faith', 'client_key', 'captcha_token'];

    public static function register(): void
    {
        register_rest_route('bcc/v1', '/removal-requests', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'create'],
            // Public on purpose, see above. RemovalRequestService checks the fields.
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

        $repository = new RemovalRequestRepository();
        $result     = (new RemovalRequestService($repository, new RemovalRequestMailer($repository), PictureBlockService::onThisServer()))->submit($input);

        $response = isset($result['error']) ? ApiResponse::fromServiceError($result) : ApiResponse::ok($result, 201);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
