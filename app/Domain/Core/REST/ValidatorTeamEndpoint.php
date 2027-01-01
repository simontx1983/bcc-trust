<?php

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Core\Services\ValidatorTeamReadService as Reads;
use BCC\Trust\Core\Support\ApiResponse;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorTeamReadRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use BCC\Trust\Onchain\Services\ValidatorStepUpService;
use BCC\Trust\Onchain\Services\ValidatorTeamService as Teams;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/** Member transport; the canonical team service owns every permission and write. */
final class ValidatorTeamEndpoint
{
    public static function register(): void
    {
        $instance = new self();
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team', [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$instance, 'team'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team/invites', [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$instance, 'invite'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team/(?P<membershipId>\d+)/remove', [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$instance, 'remove'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team/(?P<membershipId>\d+)/reconfirm', [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$instance, 'reconfirm'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team/leave', [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$instance, 'leave'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team/visibility', [
            'methods' => 'PATCH', 'callback' => [$instance, 'visibility'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team/permissions', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => [$instance, 'permissions'], 'permission_callback' => '__return_true'],
            ['methods' => 'PUT', 'callback' => [$instance, 'savePermissions'], 'permission_callback' => '__return_true'],
        ]);
        register_rest_route('bcc/v1', '/me/validator-pages/(?P<pageId>\d+)/team/revert/(?P<eventId>\d+)', [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$instance, 'revert'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/team-invites', [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$instance, 'invites'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/team-invites/(?P<membershipId>\d+)/accept', [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$instance, 'accept'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/team-invites/(?P<membershipId>\d+)/decline', [
            'methods' => WP_REST_Server::CREATABLE, 'callback' => [$instance, 'decline'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('bcc/v1', '/me/validator-teams', [
            'methods' => WP_REST_Server::READABLE, 'callback' => [$instance, 'activeTeams'], 'permission_callback' => '__return_true',
        ]);
    }

    public function team(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static fn (int $actor, int $page): WP_REST_Response => self::ok(Reads::team($actor, $page)));
    }

    public function permissions(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static fn (int $actor, int $page): WP_REST_Response => self::ok(Reads::permissions($actor, $page)));
    }

    public function invite(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static function (int $actor, int $page) use ($request): WP_REST_Response {
            $body = $request->get_json_params();
            if (!is_array($body) || !is_int($body['user_id'] ?? null) || $body['user_id'] <= 0) {
                return self::invalid('user_id');
            }
            $role = $body['role'] ?? null;
            if (!is_string($role) || !PageClaimRolePolicy::isTeamRole($role)) {
                return self::invalid('role');
            }
            $step = self::password($body, $actor, Teams::ACTION_ADD, $page, $body['user_id'], $role);
            if ($step instanceof WP_REST_Response) {
                return $step;
            }
            $result = Teams::inviteByMember($actor, $page, $body['user_id'], $role, $step);
            if (!$result['ok']) {
                return self::failure($result);
            }
            return self::savedMembership($actor, $page, $result['membership_id'], 201);
        }, true);
    }

    public function remove(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static function (int $actor, int $page) use ($request): WP_REST_Response {
            $id = self::routeId($request, 'membershipId');
            $body = $request->get_json_params();
            if ($id === null) {
                return self::invalid('membershipId');
            }
            if ($body !== null && !is_array($body)) {
                return self::invalid('body');
            }
            $member = Reads::bindingForAction($actor, $page, $id, Teams::ACTION_REMOVE);
            $step = self::password($body ?? [], $actor, Teams::ACTION_REMOVE, $page, $member['user_id'], $member['role']);
            if ($step instanceof WP_REST_Response) {
                return $step;
            }
            $result = Teams::removeByMember($actor, $page, $id, $step);
            return $result['ok'] ? self::ok(['removed' => true]) : self::failure($result);
        }, true);
    }

    public function reconfirm(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static function (int $actor, int $page) use ($request): WP_REST_Response {
            $id = self::routeId($request, 'membershipId');
            $body = $request->get_json_params();
            if ($id === null) {
                return self::invalid('membershipId');
            }
            if (!is_array($body)) {
                return self::invalid('current_password');
            }
            $member = Reads::bindingForAction($actor, $page, $id, Teams::ACTION_RECONFIRM);
            $step = self::password($body, $actor, Teams::ACTION_RECONFIRM, $page, $member['user_id'], $member['role'], true);
            if ($step instanceof WP_REST_Response) {
                return $step;
            }
            $result = Teams::reconfirm($actor, $page, $id, $step);
            if (!$result['ok']) {
                return self::failure($result);
            }
            return self::savedMembership($actor, $page, $result['membership_id']);
        }, true);
    }

    public function leave(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static function (int $actor, int $page): WP_REST_Response {
            $result = Teams::leave($actor, $page);
            return $result['ok'] ? self::ok(['left' => true]) : self::failure($result);
        }, true, true);
    }

    public function visibility(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static function (int $actor, int $page) use ($request): WP_REST_Response {
            $body = $request->get_json_params();
            if (!is_array($body) || !is_bool($body['show_publicly'] ?? null)) {
                return self::invalid('show_publicly');
            }
            $result = Teams::setVisibility($actor, $page, $body['show_publicly']);
            return $result['ok'] ? self::ok(['show_publicly' => $body['show_publicly']]) : self::failure($result);
        }, true);
    }

    public function savePermissions(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static function (int $actor, int $page) use ($request): WP_REST_Response {
            $body = $request->get_json_params();
            if (!is_array($body)) {
                return self::invalid('roles');
            }
            $step = self::password($body, $actor, Teams::ACTION_CHANGE_PERMISSIONS, $page, 0, '', true);
            if ($step instanceof WP_REST_Response) {
                return $step;
            }
            // The canonical writer checks ownership before disclosing a grid
            // field error, and parses the closed full grid under its policy.
            $result = Teams::changePermissions($actor, $page, $body['roles'] ?? null, $step);
            if (!$result['ok']) {
                return self::failure($result);
            }
            try {
                return self::ok(Reads::permissions($actor, $page));
            } catch (\Throwable) {
                return self::savedResultUnavailable();
            }
        }, true);
    }

    public function revert(WP_REST_Request $request): WP_REST_Response
    {
        return self::pageRequest($request, static function (int $actor, int $page) use ($request): WP_REST_Response {
            $id = self::routeId($request, 'eventId');
            if ($id === null) {
                return self::invalid('eventId');
            }
            $result = Teams::revert($actor, $page, $id);
            return $result['ok'] ? self::ok(['reverted' => true, 'event_id' => $result['event_id']]) : self::failure($result);
        }, true);
    }

    public function invites(WP_REST_Request $request): WP_REST_Response
    {
        return self::collectionRequest($request, false);
    }

    public function activeTeams(WP_REST_Request $request): WP_REST_Response
    {
        return self::collectionRequest($request, true);
    }

    public function accept(WP_REST_Request $request): WP_REST_Response
    {
        return self::answerInvite($request, true);
    }

    public function decline(WP_REST_Request $request): WP_REST_Response
    {
        return self::answerInvite($request, false);
    }

    /** @param callable(int,int):WP_REST_Response $handler */
    private static function pageRequest(WP_REST_Request $request, callable $handler, bool $write = false, bool $leaving = false): WP_REST_Response
    {
        return self::authenticated(static function (int $actor) use ($request, $handler, $write, $leaving): WP_REST_Response {
            $page = self::routeId($request, 'pageId');
            if ($page === null) {
                return self::invalid('pageId');
            }
            if ($write) {
                Reads::page($actor, $page);
                $leaving ? Reads::authorizeLeaving($actor, $page) : Reads::authorizeMember($actor, $page);
            }
            return $handler($actor, $page);
        }, $write);
    }

    /** @param callable(int):WP_REST_Response $handler */
    private static function authenticated(callable $handler, bool $write = false): WP_REST_Response
    {
        $actor = get_current_user_id();
        if ($actor <= 0) {
            return self::error('bcc_unauthorized', 401);
        }
        try {
            if ($write && !RateLimiter::allow('validator_team_write')) {
                $denial = RateLimiter::lastDenial();
                return self::failure(['reason' => 'rate_limited', 'retry_after' => $denial['retry_after'] ?? 60]);
            }
            return $handler($actor);
        } catch (RelationshipRefusal $e) {
            return self::failure(['reason' => $e->reason, 'status' => $e->status]);
        } catch (RepositoryReadFailure) {
            return self::unavailable();
        } catch (\Throwable) {
            return self::unavailable();
        }
    }

    private static function collectionRequest(WP_REST_Request $request, bool $active): WP_REST_Response
    {
        return self::authenticated(static function (int $actor) use ($request, $active): WP_REST_Response {
            $query = $request->get_query_params();
            $limit = self::positive($query['limit'] ?? ValidatorTeamReadRepository::DEFAULT_LIMIT);
            $before = !isset($query['cursor']) || $query['cursor'] === '' ? 0 : self::positive($query['cursor']);
            if ($limit === null || $limit > ValidatorTeamReadRepository::MAX_LIMIT || $before === null) {
                return self::invalid($before === null ? 'cursor' : 'limit');
            }
            return self::ok($active ? Reads::activeTeams($actor, $before, $limit) : Reads::invites($actor, $before, $limit));
        });
    }

    private static function answerInvite(WP_REST_Request $request, bool $accept): WP_REST_Response
    {
        return self::authenticated(static function (int $actor) use ($request, $accept): WP_REST_Response {
            $id = self::routeId($request, 'membershipId');
            if ($id === null) {
                return self::invalid('membershipId');
            }
            $member = ClaimRepository::teamMembershipStrict($id);
            if ($member === null || $member['user_id'] !== $actor) {
                return self::error('bcc_not_found', 404);
            }
            Reads::page($actor, $member['page_id']);
            $result = $accept ? Teams::accept($actor, $id) : Teams::decline($actor, $id);
            if (!$result['ok']) {
                return self::failure($result);
            }
            return $accept ? self::savedMembership($actor, $member['page_id'], $result['membership_id']) : self::ok(['declined' => true]);
        }, true);
    }

    /**
     * Only a JSON password enters the existing password-only bound-grant path.
     * The grant never leaves this request; the writer spends it under lock.
     * @param array<mixed> $body
     */
    private static function password(array $body, int $actor, string $action, int $page, int $target, string $role, bool $required = false): WP_REST_Response|string|null
    {
        if (!array_key_exists('current_password', $body)) {
            return $required ? self::invalid('current_password') : null;
        }
        $password = $body['current_password'];
        if (!is_string($password) || $password === '' || !mb_check_encoding($password, 'UTF-8')) {
            return self::invalid('current_password');
        }
        $credential = new WP_REST_Request('POST');
        $credential->set_header('Content-Type', 'application/json');
        $credential->set_body(json_encode(['current_password' => $password], JSON_THROW_ON_ERROR));
        $result = ValidatorStepUpService::start($credential, $actor, $action, $page, $target, $role);
        return $result['ok'] ? $result['step_up_id'] : self::failure($result);
    }

    private static function savedMembership(int $actor, int $page, int $id, int $status = 200): WP_REST_Response
    {
        try {
            return self::ok(['membership' => Reads::membership($actor, $page, $id)], $status);
        } catch (\Throwable) {
            return self::savedResultUnavailable();
        }
    }

    /** @param array<string,mixed> $result */
    private static function failure(array $result): WP_REST_Response
    {
        $reason = $result['reason'] ?? $result['error'] ?? 'unavailable';
        if ($reason === 'rate_limited') {
            $retry = $result['retry_after'] ?? 60;
            $retry = is_int($retry) ? max(1, $retry) : 60;
            $response = self::error('bcc_rate_limited', 429, ['retry_after' => $retry]);
            $response->header('Retry-After', (string) $retry);
            return $response;
        }
        if (in_array($reason, ['invalid_request', 'invalid_field', 'password_required', 'password_not_set'], true)) {
            $field = $result['field'] ?? (in_array($reason, ['password_required', 'password_not_set'], true) ? 'current_password' : 'body');
            return self::invalid(is_string($field) ? $field : 'body');
        }
        if (in_array($reason, ['credential_invalid', 'password_unknown'], true)) {
            return self::error('bcc_forbidden', 403, ['reason' => 'credential_invalid']);
        }
        if ($reason === 'forbidden') {
            return self::error('bcc_forbidden', 403);
        }
        if ($reason === 'step_up_invalid') {
            return self::error('bcc_step_up_failed', 403, ['reason' => 'mismatch']);
        }
        if (in_array($reason, ['membership_not_found', 'not_a_validator_page'], true)) {
            return self::error('bcc_not_found', 404);
        }
        if (in_array($reason, ['invite_not_possible', 'already_member', 'invite_pending', 'is_owner', 'not_pending', 'invite_expired',
            'role_not_allowed', 'ownership_unresolved', 'revert_stale', 'not_revertable', 'use_leave'], true)) {
            return self::error('bcc_conflict', 409, ['reason' => $reason]);
        }
        return self::unavailable();
    }

    private static function routeId(WP_REST_Request $request, string $field): ?int
    {
        return self::positive($request->get_url_params()[$field] ?? null);
    }

    private static function positive(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }
        if (!is_string($raw) || preg_match('/^[1-9][0-9]*$/D', $raw) !== 1) {
            return null;
        }
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($id) ? $id : null;
    }

    /** @param array<string,mixed> $data */
    private static function ok(array $data, int $status = 200): WP_REST_Response
    {
        return self::privateResponse(ApiResponse::ok($data, $status));
    }

    /** @param array<string,mixed> $data */
    private static function error(string $code, int $status, array $data = []): WP_REST_Response
    {
        return self::privateResponse(ApiResponse::error($code, 'The request could not be completed.', $status, $data));
    }

    private static function invalid(string $field): WP_REST_Response
    {
        return self::error('bcc_invalid_request', 422, ['field' => $field]);
    }

    private static function unavailable(): WP_REST_Response
    {
        return self::error('bcc_unavailable', 503);
    }

    private static function savedResultUnavailable(): WP_REST_Response
    {
        return self::privateResponse(ApiResponse::error('bcc_unavailable',
            'The change was saved, but its latest result could not be read. Refresh before trying again.',
            503, ['reason' => 'result_unavailable', 'committed' => true]));
    }

    private static function privateResponse(WP_REST_Response $response): WP_REST_Response
    {
        $response->header('Cache-Control', 'private, no-store');
        $response->header('Vary', 'Authorization, Cookie');
        return $response;
    }
}
