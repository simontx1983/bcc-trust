<?php

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\ProfilePostService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Core\Support\UserSlugResolver;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Posts from others" on a member's profile. Signed-in members only; the
 * rules are in ProfilePostAccess and ProfilePostService.
 *
 *   - GET    /users/{handle}/profile-posts  ?cursor=&limit=&post=
 *   - POST   /users/{handle}/profile-posts  {body} → 201 {post}
 *   - DELETE /profile-posts/{id}            → 200 {deleted: true}
 */
final class ProfilePostsEndpoint
{
    private const ROUTE_NAMESPACE = 'bcc/v1';

    public function __construct(private readonly ProfilePostService $service)
    {
    }

    public static function register(): void
    {
        $instance = new self(Plugin::instance()->profilePostService());
        $slug     = ['required' => true, 'sanitize_callback' => 'sanitize_user'];

        register_rest_route(self::ROUTE_NAMESPACE, '/users/(?P<slug>' . UsersEndpoint::HANDLE_PATTERN . ')/profile-posts', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'list'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'slug'   => $slug,
                    'cursor' => ['required' => false, 'sanitize_callback' => 'absint', 'default' => 0],
                    'limit'  => ['required' => false, 'sanitize_callback' => 'absint', 'default' => ProfilePostService::PAGE_DEFAULT],
                    'post'   => ['required' => false, 'sanitize_callback' => 'absint', 'default' => 0],
                ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'create'],
                'permission_callback' => '__return_true',
                'args'                => ['slug' => $slug, 'body' => ['required' => true, 'type' => 'string']],
            ],
        ]);

        register_rest_route(self::ROUTE_NAMESPACE, '/profile-posts/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => [$instance, 'delete'],
            'permission_callback' => '__return_true',
            'args'                => ['id' => ['required' => true, 'type' => 'integer', 'minimum' => 1]],
        ]);
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function list(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        $ownerId  = self::profileFor($request, $viewerId);
        if ($ownerId instanceof WP_REST_Response) {
            return self::respond($ownerId);
        }

        return self::respond($this->service->page(
            $viewerId,
            $ownerId,
            (int) $request->get_param('limit'),
            (int) $request->get_param('cursor'),
            (int) $request->get_param('post')
        ));
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function create(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        $ownerId  = self::profileFor($request, $viewerId);
        if ($ownerId instanceof WP_REST_Response) {
            return self::respond($ownerId);
        }

        return self::respond($this->service->create($viewerId, $ownerId, (string) $request->get_param('body')), 201);
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function delete(WP_REST_Request $request): WP_REST_Response
    {
        return self::respond($this->service->delete(get_current_user_id(), (int) $request->get_param('id')));
    }

    /**
     * The member whose profile this is, or the answer that ends the request.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private static function profileFor(WP_REST_Request $request, int $viewerId): int|WP_REST_Response
    {
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }
        $ownerId = UserSlugResolver::resolve((string) $request->get_param('slug'));
        if ($ownerId === 0) {
            return ApiResponse::error('bcc_not_found', 'User not found.', 404);
        }

        return ProfilePostAccess::mayOpen($viewerId, $ownerId) ? $ownerId : ProfileAccess::forbidden();
    }

    /** @param array<string, mixed>|WP_REST_Response $result the service's answer, or a finished one */
    private static function respond(array|WP_REST_Response $result, int $okStatus = 200): WP_REST_Response
    {
        $response = match (true) {
            $result instanceof WP_REST_Response => $result,
            isset($result['error'])             => ApiResponse::fromServiceError($result),
            default                             => ApiResponse::ok($result, $okStatus),
        };
        $response->header('Cache-Control', 'private, no-store');

        return $response;
    }
}
