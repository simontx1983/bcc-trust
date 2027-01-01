<?php
/**
 * Halls Endpoint
 *
 * Routes:
 *   - GET    /bcc/v1/halls                     — paginated catalog (§4.7)
 *   - GET    /bcc/v1/halls/(?P<slug>...)       — single Hall detail
 *   - POST   /bcc/v1/me/halls/(?P<id>\d+)/primary    — set viewer's home Hall
 *   - DELETE /bcc/v1/me/halls/primary                — clear viewer's home Hall
 *   - POST   /bcc/v1/me/halls/(?P<id>\d+)/membership — join the Hall
 *   - DELETE /bcc/v1/me/halls/(?P<id>\d+)/membership — leave the Hall
 *
 * Per contract §4.7. Read endpoints accept anonymous OR bearer auth;
 * mutation endpoints require auth and 401 anonymously. Set-primary is
 * gated on actual membership (returns bcc_forbidden if the user isn't
 * already a member of the group). Join/leave delegate to PeepSo's
 * canonical group write API via PeepSoGroupWriter (§C2 single-graph
 * rule); leaving the primary Hall atomically clears the primary
 * pointer.
 *
 * Pagination: offset envelope (page / page_size / total / total_pages)
 * per §1.5 — Halls is a directory, not a time-ordered feed.
 *
 * @package BCC\Trust\Core\REST
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BoundedIntParam;
use BCC\Trust\Core\Support\FeedUnavailable;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class HallsEndpoint
{
    private const ROUTE_NAMESPACE   = 'bcc/v1';
    private const ROUTE_PATH        = '/halls';
    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE     = 50;

    /**
     * GET /halls `kind`: the Hall kinds bcc-core's Hall-kind filter takes
     * (PeepSoGroupRepository::HALL_KIND_CHAIN / HALL_KIND_TOPIC). Literals,
     * paired with those constants, so loading this endpoint never loads
     * bcc-core; HallKindFilterIntegrationTest pins the pairing.
     */
    public const HALL_KINDS = ['chain', 'topic'];

    /**
     * The `kind` param as bcc-core's Hall-kind filter takes it: null when
     * absent, false when it is not a Hall kind.
     *
     * @return 'chain'|'topic'|null|false
     */
    public static function hallKind(string $kind): string|null|false
    {
        return match ($kind) {
            ''      => null,
            'chain' => 'chain',
            'topic' => 'topic',
            default => false,
        };
    }

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE_PATH, [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$instance, 'handle'],
            'permission_callback' => '__return_true', // anon allowed per contract §4.7
            'args' => [
                'page' => [
                    'required'          => false,
                    'type'              => 'integer',
                    'default'           => 1,
                    'minimum'           => 1,
                    'sanitize_callback' => 'absint',
                ],
                'page_size' => [
                    'required'          => false,
                    'type'              => 'integer',
                    'default'           => self::DEFAULT_PAGE_SIZE,
                    'minimum'           => 1,
                    'maximum'           => self::MAX_PAGE_SIZE,
                    'sanitize_callback' => 'absint',
                ],
                'chain' => [
                    'required'          => false,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                // chain | topic; the handler refuses anything else (as /groups does its kind).
                'kind'  => ['sanitize_callback' => 'sanitize_key'],
                'q' => [
                    'required'          => false,
                    'type'              => 'string',
                    // A longer q is a 400 before the handler runs; the
                    // handler checks again (same wiring as GET /cards).
                    'maxLength'         => CardsListEndpoint::Q_MAX_LENGTH,
                    'validate_callback' => 'rest_validate_request_arg',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/halls/(?P<slug>' . CardsEndpoint::ID_PATTERN . ')',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'showBySlug'],
                'permission_callback' => '__return_true',
                'args' => [
                    'slug' => [
                        'required'          => true,
                        'type'              => 'string',
                        // Keeps the percent octets, as on /cards/:type/:id.
                        'sanitize_callback' => [BoundedIntParam::class, 'keepScalar'],
                    ],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/halls/(?P<id>\d+)/primary',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'setPrimary'],
                'permission_callback' => '__return_true',
                'args' => [
                    'id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/halls/primary',
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$instance, 'clearPrimary'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::ROUTE_NAMESPACE,
            '/me/halls/(?P<id>\d+)/membership',
            [
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$instance, 'join'],
                    'permission_callback' => '__return_true',
                    'args' => [
                        'id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
                [
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => [$instance, 'leave'],
                    'permission_callback' => '__return_true',
                    'args' => [
                        'id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        $page     = (int) $request->get_param('page');
        $pageSize = (int) $request->get_param('page_size');
        $chainRaw = $request->get_param('chain');
        $chain    = is_string($chainRaw) && $chainRaw !== '' ? $chainRaw : null;
        $query    = (string) $request->get_param('q');

        // A name search is the expensive call, so only searches are
        // throttled, with GET /cards's numbers. Before any query work.
        if ($query !== '' && !\BCC\Core\Security\Throttle::allow('halls_list', CardsListEndpoint::Q_RATE_LIMIT, CardsListEndpoint::Q_RATE_WINDOW)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many searches. Please wait a few seconds.', 429);
        }
        // Defence in depth behind the arg's maxLength.
        if (mb_strlen($query) > CardsListEndpoint::Q_MAX_LENGTH) {
            return ApiResponse::error(
                'bcc_invalid_request',
                sprintf('q must be at most %d characters.', CardsListEndpoint::Q_MAX_LENGTH),
                400
            );
        }

        // `kind` keeps chain Halls or topic Halls (bcc-core's Hall-kind
        // filter); any other value is a 400 naming the accepted ones.
        $kind = self::hallKind((string) $request->get_param('kind'));
        if ($kind === false) {
            return ApiResponse::error(
                'bcc_invalid_request',
                'kind must be one of: ' . implode(', ', self::HALL_KINDS) . '.',
                400
            );
        }

        if ($page < 1) {
            $page = 1;
        }
        if ($pageSize < 1) {
            $pageSize = self::DEFAULT_PAGE_SIZE;
        }

        $payload = Plugin::instance()->hallsService()->getHalls(
            $viewerId,
            $page,
            $pageSize,
            $chain,
            $query,
            $kind
        );

        // The list could not be read: a retryable 503 that no cache keeps,
        // not an empty directory a shared cache would hold for 5 minutes.
        if ($payload === null) {
            return FeedUnavailable::response('Halls are temporarily unavailable. Please try again.');
        }

        $response = ApiResponse::ok($payload);

        // §F-27 — this payload is PER-VIEWER: every row carries
        // `viewer_membership` (`is_member`, `is_primary`, `joined_at`)
        // from `renderViewerMembership()`. It was sent as
        // `public, max-age=300`, which lets any shared cache store one
        // signed-in member's membership state and hand it to a different
        // viewer, or to anonymous visitors, for up to five minutes.
        //
        // Nothing would look broken while that happened: the response is
        // well-formed and plausible, just someone else's.
        //
        // Same posture as `showBySlug()` below, deliberately mirrored
        // rather than invented: anonymous has no viewer bits to leak and
        // stays cacheable; a signed-in read is private and not stored.
        $response->header(
            'Cache-Control',
            $viewerId > 0 ? 'private, no-store' : 'public, max-age=300'
        );

        // ⚠ Sent UNCONDITIONALLY, including for anonymous. `private`
        // tells a shared cache not to store the signed-in variant, but it
        // says nothing about an ANONYMOUS response already in the cache
        // being replayed to a signed-in viewer on the same URL. Vary is
        // what keys those apart.
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function showBySlug(WP_REST_Request $request): WP_REST_Response
    {
        $slug = (string) $request->get_param('slug');
        if ($slug === '') {
            return ApiResponse::error('bcc_invalid_request', 'Slug is required.', 400);
        }

        $viewerId = get_current_user_id();
        $stored   = CardViewService::canonicalSlugFor($slug);
        try {
            $payload = $stored === null ? null : Plugin::instance()->hallsService()->getHall($viewerId, $stored);
        } catch (RepositoryReadFailure) {
            return FeedUnavailable::response('This Hall is temporarily unavailable. Please try again.');
        }

        if ($payload === null) {
            return ApiResponse::error('bcc_not_found', 'Hall not found.', 404);
        }

        $response = ApiResponse::ok($payload);
        // Same per-viewer behaviour as the directory: short cache for
        // anonymous reads, no-store when the response carries viewer
        // membership state (any logged-in viewer).
        $cacheCtl = $viewerId > 0 ? 'private, no-store' : 'public, max-age=300';
        $response->header('Cache-Control', $cacheCtl);

        // F-666 — sent UNCONDITIONALLY, as on the directory above. `private`
        // keeps the signed-in body out of a shared cache, but says nothing
        // about an ANONYMOUS body already stored under the same URL being
        // replayed to a signed-in viewer. Vary is what keys those apart.
        $response->header('Vary', 'Authorization, Cookie');

        return $response;
    }

    public function setPrimary(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $viewerId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        $groupId = (int) $request->get_param('id');
        $result  = Plugin::instance()->hallsService()->setPrimaryHall($viewerId, $groupId);

        if (isset($result['error'])) {
            $code   = (string) $result['error'];
            $status = match ($code) {
                'bcc_unauthorized'    => 401,
                'bcc_forbidden'       => 403,
                'bcc_invalid_request' => 400,
                'bcc_unavailable'     => 503,
                default               => 400,
            };
            return ApiResponse::error($code, (string) ($result['message'] ?? ''), $status);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    public function clearPrimary(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Per-ACCOUNT limit on cheap self-scoped writes (F-134).
        if (!\BCC\Core\Security\Throttle::allow('me_write', \BCC\Trust\Core\REST\Auth\AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $viewerId)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests. Please slow down.', 429);
        }

        $result = Plugin::instance()->hallsService()->clearPrimaryHall($viewerId);

        if (isset($result['error'])) {
            $code = (string) $result['error'];
            return ApiResponse::error($code, (string) ($result['message'] ?? ''), 400);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    public function join(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Rate-limit FIRST (throttle-before-credentials rule): the cheap
        // fail-closed counter rejects floods before the suspension gate's
        // permission read. Parity with the plain-group join bucket
        // (MyGroupsEndpoint) so this membership-write door can't be used
        // to spray peepso_group_user rows.
        if (!\BCC\Core\Security\Throttle::allow('hall_join:' . $viewerId, 10, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        // Suspended accounts must not walk back into a community. The join
        // lands members via the trusted PeepSoGroupWriter door (bypassing
        // PeepSo's own UI approval), so the suspension gate has to be
        // enforced HERE — HallsService gates type/privacy but never
        // suspension. Admin bypass off: a suspended account is blocked
        // regardless of role. Parity with MyGroupsEndpoint::postJoin
        // [audit M — group-rejoin].
        // `reason_code` (F-505): the frontend may not render the message, so
        // the code is what tells this refusal from the service's two 403s.
        if (!\BCC\Core\Permissions\Permissions::is_not_suspended($viewerId, false)) {
            return ApiResponse::error('bcc_forbidden', 'Your account is suspended.', 403, ['reason_code' => 'account_suspended']);
        }

        $groupId = (int) $request->get_param('id');
        $result  = Plugin::instance()->hallsService()->joinHall($viewerId, $groupId);

        if (isset($result['error'])) {
            $code   = (string) $result['error'];
            $status = self::statusForCode($code);
            $data   = isset($result['data']) && is_array($result['data']) ? $result['data'] : null;
            return ApiResponse::error($code, (string) ($result['message'] ?? ''), $status, $data);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    public function leave(WP_REST_Request $request): WP_REST_Response
    {
        $viewerId = get_current_user_id();
        if ($viewerId <= 0) {
            return ApiResponse::error('bcc_unauthorized', 'Sign in required.', 401);
        }

        // Its own bucket, as on the other three leave doors (group_leave,
        // holder_group_leave, validator_group_leave; F-668, private
        // tracker). Before any membership read.
        if (!\BCC\Core\Security\Throttle::allow('hall_leave:' . $viewerId, 10, 60)) {
            return ApiResponse::error('bcc_rate_limited', 'Too many requests.', 429);
        }

        $groupId = (int) $request->get_param('id');
        $result  = Plugin::instance()->hallsService()->leaveHall($viewerId, $groupId);

        if (isset($result['error'])) {
            $code   = (string) $result['error'];
            $status = self::statusForCode($code);
            // `reason_code` (the owner refusal, F-667) travels in error.data.
            $data = isset($result['data']) && is_array($result['data']) ? $result['data'] : null;
            return ApiResponse::error($code, (string) ($result['message'] ?? ''), $status, $data);
        }

        $response = ApiResponse::ok($result);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    private static function statusForCode(string $code): int
    {
        return match ($code) {
            'bcc_unauthorized'    => 401,
            'bcc_forbidden'       => 403,
            'bcc_not_found'       => 404,
            'bcc_invalid_request' => 400,
            'bcc_unavailable'     => 503,
            default               => 400,
        };
    }
}
