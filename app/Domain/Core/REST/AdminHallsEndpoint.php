<?php
/**
 * Admin Halls API (F-597, topic Halls step 3a). Site administrators only.
 *
 *   GET   /bcc/v1/admin/halls                 — published Halls, or archived ones (status, kind, chain, q filters)
 *   POST  /bcc/v1/admin/halls                 — create a topic Hall
 *   GET   /bcc/v1/admin/halls/{id}            — one Hall, in any post status
 *   PATCH /bcc/v1/admin/halls/{id}            — edit a Hall's name, description or topic label
 *   POST  /bcc/v1/admin/halls/{id}/archive    — archive a Hall (re-asks `current_password`)
 *   POST  /bcc/v1/admin/halls/{id}/unarchive  — bring an archived Hall back
 *
 * Every refusal carries `error.data.reason` (and `field` / `rule` for a bad
 * value): admin UIs key their copy on the code and `data`, never on the
 * message.
 *
 * Gated as AdminReportsEndpoint is: BearerAuth::requireAdmin() as the
 * permission_callback, and the same check again in every handler
 * (adminGate()), which also answers in the BCC envelope. Every response is
 * `no-store`. The rules live in AdminHallsService.
 *
 * @package BCC\Trust\Core\REST
 */

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Services\AdminHallsService;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Onchain\Services\HallProvisioningService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminHallsEndpoint
{
    private const ROUTE_NAMESPACE   = 'bcc/v1';
    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE     = 50;

    /** The fields PATCH accepts. */
    private const EDITABLE = ['name', 'description', 'topic_label'];

    public static function register(): void
    {
        $instance = new self();

        register_rest_route(self::ROUTE_NAMESPACE, '/admin/halls', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'list'],
                'permission_callback' => [BearerAuth::class, 'requireAdmin'],
                'args'                => [
                    'page'      => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint'],
                    'page_size' => ['type' => 'integer', 'default' => self::DEFAULT_PAGE_SIZE, 'minimum' => 1, 'maximum' => self::MAX_PAGE_SIZE, 'sanitize_callback' => 'absint'],
                    // chain | topic; the handler refuses anything else (as GET /halls does).
                    'kind'      => ['sanitize_callback' => 'sanitize_key'],
                    // active (default) | archived; the handler refuses anything else.
                    'status'    => ['sanitize_callback' => 'sanitize_key'],
                    'chain'     => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'q'         => [
                        'type'              => 'string',
                        'maxLength'         => CardsListEndpoint::Q_MAX_LENGTH,
                        'validate_callback' => 'rest_validate_request_arg',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$instance, 'create'],
                'permission_callback' => [BearerAuth::class, 'requireAdmin'],
                'args'                => [
                    'name'        => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'topic_slug'  => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'topic_label' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'description' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_textarea_field'],
                ],
            ],
        ]);

        register_rest_route(self::ROUTE_NAMESPACE, '/admin/halls/(?P<id>\d+)', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$instance, 'show'],
                'permission_callback' => [BearerAuth::class, 'requireAdmin'],
                'args'                => [
                    'id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
                ],
            ],
            [
                'methods'             => 'PATCH',
                'callback'            => [$instance, 'update'],
                'permission_callback' => [BearerAuth::class, 'requireAdmin'],
                'args'                => [
                    'id'          => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
                    'name'        => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'topic_label' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'description' => ['type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
                ],
            ],
        ]);

        // A password is never sanitized: it is checked exactly as typed.
        register_rest_route(self::ROUTE_NAMESPACE, '/admin/halls/(?P<id>\d+)/archive', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$instance, 'archive'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
            'args'                => [
                'id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
            ],
        ]);

        register_rest_route(self::ROUTE_NAMESPACE, '/admin/halls/(?P<id>\d+)/unarchive', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$instance, 'unarchive'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
            'args'                => [
                'id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
            ],
        ]);
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        $gateError = self::adminGate();
        if ($gateError !== null) {
            return $gateError;
        }

        $kind = HallsEndpoint::hallKind((string) $request->get_param('kind'));
        if ($kind === false) {
            return self::noStore(ApiResponse::error('bcc_invalid_request', 'kind must be one of: ' . implode(', ', HallsEndpoint::HALL_KINDS) . '.', 400, ['reason' => 'invalid_value', 'field' => 'kind', 'rule' => 'format']));
        }
        $query = (string) $request->get_param('q');
        if (mb_strlen($query) > CardsListEndpoint::Q_MAX_LENGTH) {
            return self::noStore(ApiResponse::error('bcc_invalid_request', sprintf('q must be at most %d characters.', CardsListEndpoint::Q_MAX_LENGTH), 400, ['reason' => 'invalid_value', 'field' => 'q', 'rule' => 'too_long']));
        }
        $status = (string) $request->get_param('status');
        $status = $status === '' ? 'active' : $status;
        if (!in_array($status, AdminHallsService::STATUSES, true)) {
            return self::noStore(ApiResponse::error('bcc_invalid_request', 'status must be one of: ' . implode(', ', AdminHallsService::STATUSES) . '.', 400, ['reason' => 'invalid_value', 'field' => 'status', 'rule' => 'format']));
        }
        $chainRaw = $request->get_param('chain');
        $chain    = is_string($chainRaw) && $chainRaw !== '' ? $chainRaw : null;
        $page     = max(1, (int) $request->get_param('page'));
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, (int) ($request->get_param('page_size') ?: self::DEFAULT_PAGE_SIZE)));

        $result = self::service()->list($page, $pageSize, $kind, $chain, $query, $status);
        if (isset($result['error'])) {
            return self::noStore(ApiResponse::error($result['error'], $result['message'], self::statusForCode($result['error'])));
        }

        return self::noStore(ApiResponse::ok($result));
    }

    /**
     * Archive a Hall. The body carries `current_password`; see
     * AdminHallsService::archive() for every refusal and its order.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function archive(WP_REST_Request $request): WP_REST_Response
    {
        $gateError = self::adminGate();
        if ($gateError !== null) {
            return $gateError;
        }

        return self::statusChange(self::service()->archive((int) $request->get_param('id'), $request, get_current_user_id()));
    }

    /** @param WP_REST_Request<array<string, mixed>> $request */
    public function unarchive(WP_REST_Request $request): WP_REST_Response
    {
        $gateError = self::adminGate();
        if ($gateError !== null) {
            return $gateError;
        }

        return self::statusChange(self::service()->unarchive((int) $request->get_param('id'), get_current_user_id()));
    }

    /**
     * An archive or unarchive result as a response: 200 `{hall,
     * audit_degraded}`, or the refusal in the envelope. A rate-limited
     * refusal also carries `Retry-After`. Public, as createStatus() is, so
     * the mapping is tested on its own.
     *
     * @param array<string, mixed> $result
     */
    public static function statusChange(array $result): WP_REST_Response
    {
        if (!isset($result['error'])) {
            return self::noStore(ApiResponse::ok($result));
        }

        $code     = (string) $result['error'];
        $data     = is_array($result['data'] ?? null) ? $result['data'] : [];
        $response = ApiResponse::error($code, (string) ($result['message'] ?? ''), self::statusForCode($code), $data);
        if ($code === 'bcc_rate_limited') {
            $response->header('Retry-After', (string) (int) ($data['retry_after'] ?? 60));
        }

        return self::noStore($response);
    }

    public function create(WP_REST_Request $request): WP_REST_Response
    {
        $gateError = self::adminGate();
        if ($gateError !== null) {
            return $gateError;
        }

        $fields = [];
        foreach (['name', 'topic_slug', 'topic_label', 'description'] as $key) {
            $value = $request->get_param($key);
            if ($value !== null && !is_string($value)) {
                return self::noStore(ApiResponse::error('bcc_invalid_request', "{$key} must be a string.", 400, ['reason' => 'invalid_value', 'field' => $key, 'rule' => 'format']));
            }
            $fields[$key] = (string) $value;
        }

        $result = self::service()->create($fields['name'], $fields['topic_slug'], $fields['topic_label'], $fields['description']);
        if (isset($result['error'])) {
            return self::noStore(ApiResponse::error($result['error'], $result['message'], self::statusForCode($result['error']), $result['data']));
        }

        [$status, $code] = self::createStatus($result['status'], $result['failure_code']);
        if ($code !== null) {
            return self::noStore(ApiResponse::error($code, $result['message'], $status, self::createErrorData($result['status'], $result['failure_code'], $result['group_id'])));
        }

        return self::noStore(ApiResponse::ok([
            'status'         => $result['status'],
            'message'        => $result['message'],
            'hall'           => $result['hall'],
            'audit_degraded' => $result['audit_degraded'],
        ], $status));
    }

    public function show(WP_REST_Request $request): WP_REST_Response
    {
        $gateError = self::adminGate();
        if ($gateError !== null) {
            return $gateError;
        }

        $result = self::service()->get((int) $request->get_param('id'));
        if (isset($result['error'])) {
            return self::noStore(ApiResponse::error($result['error'], $result['message'], self::statusForCode($result['error'])));
        }

        return self::noStore(ApiResponse::ok($result));
    }

    public function update(WP_REST_Request $request): WP_REST_Response
    {
        $gateError = self::adminGate();
        if ($gateError !== null) {
            return $gateError;
        }

        $changes = [];
        foreach (self::EDITABLE as $key) {
            $value = $request->get_param($key);
            if ($value === null) {
                continue;
            }
            if (!is_string($value)) {
                return self::noStore(ApiResponse::error('bcc_invalid_request', "{$key} must be a string.", 400, ['reason' => 'invalid_value', 'field' => $key, 'rule' => 'format']));
            }
            $changes[$key] = $value;
        }

        $result = self::service()->update((int) $request->get_param('id'), $changes, get_current_user_id());
        if (isset($result['error'])) {
            return self::noStore(ApiResponse::error($result['error'], $result['message'], self::statusForCode($result['error']), $result['data'] ?? []));
        }

        return self::noStore(ApiResponse::ok($result));
    }

    /**
     * A create refusal's `error.data`: a machine-readable `reason`, and the
     * existing Hall's id when the topic already has one.
     *
     * @return array<string, int|string>
     */
    public static function createErrorData(string $status, ?string $failureCode, int $groupId): array
    {
        return match (true) {
            $status === 'exists'  => ['reason' => 'topic_exists', 'group_id' => $groupId],
            $status === 'busy'    => ['reason' => 'create_in_progress'],
            $failureCode === HallProvisioningService::FAIL_SLUG_TAKEN      => ['reason' => 'address_taken'],
            $status === 'skipped' => ['reason' => 'invalid_value'],
            $failureCode === HallProvisioningService::FAIL_READ_UNVERIFIED => ['reason' => 'unverified'],
            default               => ['reason' => 'create_failed'],
        };
    }

    /**
     * A create result's HTTP status, and its error code (null on success).
     *
     * @return array{0: int, 1: string|null}
     */
    public static function createStatus(string $status, ?string $failureCode): array
    {
        return match ($status) {
            'created', 'incomplete' => [201, null],
            'exists', 'busy'        => [409, 'bcc_conflict'],
            'skipped'               => $failureCode === HallProvisioningService::FAIL_SLUG_TAKEN
                ? [409, 'bcc_conflict']
                : [400, 'bcc_invalid_request'],
            default                 => [503, 'bcc_unavailable'],
        };
    }

    private static function statusForCode(string $code): int
    {
        return match ($code) {
            'bcc_unauthorized'    => 401,
            'bcc_forbidden'       => 403,
            'bcc_step_up_failed'  => 403,
            'bcc_not_found'       => 404,
            'bcc_invalid_request' => 400,
            'bcc_conflict'        => 409,
            'bcc_rate_limited'    => 429,
            default               => 503,
        };
    }

    private static function service(): AdminHallsService
    {
        return new AdminHallsService();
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
