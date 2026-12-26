<?php

namespace {
    final class WP_REST_Request
    {
        public array $url = [];
        public array $query = [];
        public mixed $json = [];
        public function __construct(string $method = 'POST') {}
        public function get_url_params(): array { return $this->url; }
        public function get_query_params(): array { return $this->query; }
        public function get_json_params(): mixed { return $this->json; }
        public function get_param(string $key): mixed { return $this->query[$key] ?? $this->json[$key] ?? $this->url[$key] ?? null; }
        public function set_header(string $key, string $value): void {}
        public function set_body(string $body): void { $this->json = json_decode($body, true, 512, JSON_THROW_ON_ERROR); }
    }
    final class WP_REST_Response
    {
        public array $headers = [];
        public function __construct(public array $data, public int $status = 200) {}
        public function header(string $name, string $value): void { $this->headers[$name] = $value; }
        public function get_data(): array { return $this->data; }
        public function get_status(): int { return $this->status; }
        public function get_headers(): array { return $this->headers; }
    }
    final class WP_REST_Server { public const CREATABLE = 'POST'; public const READABLE = 'GET'; }
    function get_current_user_id(): int { return $GLOBALS['team_endpoint']['actor']; }
    function register_rest_route(string $namespace, string $route, array $options): void { $GLOBALS['team_endpoint']['routes'][$namespace . $route] = $options; }
}

namespace BCC\Trust\Core\Support {
    final class ReactionTypeRegistry { public static function all(): array { return []; } }
}

namespace BCC\Trust\Core\Security {
    final class RateLimiter
    {
        public static function allow(string $action): bool { $GLOBALS['team_endpoint']['rate_calls'][] = $action; return $GLOBALS['team_endpoint']['rate_ok']; }
        public static function lastDenial(): array { return ['retry_after' => 17]; }
    }
}

namespace BCC\Trust\Core\Services {
    final class ValidatorTeamReadService
    {
        public static function page(int $actor, int $page): array
        {
            $GLOBALS['team_endpoint']['page_calls'][] = [$actor, $page];
            if ($GLOBALS['team_endpoint']['page_failure'] === 'hidden') {
                throw new \BCC\Trust\Onchain\Services\RelationshipRefusal('not_a_validator_page', 404);
            }
            if ($GLOBALS['team_endpoint']['page_failure'] === 'unavailable') {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'private detail');
            }
            return ['page_id' => $page, 'title' => 'Example', 'slug' => 'example'];
        }
        public static function team(int $actor, int $page): array { $GLOBALS['team_endpoint']['reads'][] = ['team', $actor, $page]; return ['items' => []]; }
        public static function authorizeMember(int $actor, int $page): void
        {
            $GLOBALS['team_endpoint']['authorization_calls'][] = [$actor, $page];
            if (!$GLOBALS['team_endpoint']['member_allowed']) {
                throw new \BCC\Trust\Onchain\Services\RelationshipRefusal('forbidden', 403);
            }
        }
        public static function authorizeLeaving(int $actor, int $page): void
        {
            $GLOBALS['team_endpoint']['leaving_calls'][] = [$actor, $page];
            if (!$GLOBALS['team_endpoint']['leaving_allowed']) {
                throw new \BCC\Trust\Onchain\Services\RelationshipRefusal('forbidden', 403);
            }
        }
        public static function permissions(int $actor, int $page): array
        {
            self::resultGate();
            $GLOBALS['team_endpoint']['reads'][] = ['permissions', $actor, $page];
            return ['roles' => [], 'can' => ['edit_permissions' => ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null]]];
        }
        public static function binding(int $page, int $id): array
        {
            $GLOBALS['team_endpoint']['binding_calls'][] = [$page, $id];
            $member = $GLOBALS['team_endpoint']['member'];
            if ($member === null || $member['page_id'] !== $page || $member['membership_id'] !== $id) {
                throw new \BCC\Trust\Onchain\Services\RelationshipRefusal('membership_not_found', 404);
            }
            return $member;
        }
        public static function bindingForAction(int $actor, int $page, int $id, string $action): array
        {
            $GLOBALS['team_endpoint']['scope_calls'][] = [$actor, $page, $id, $action];
            if (!$GLOBALS['team_endpoint']['management_allowed']) {
                throw new \BCC\Trust\Onchain\Services\RelationshipRefusal('role_not_allowed', 409);
            }
            $member = self::binding($page, $id);
            if (!$GLOBALS['team_endpoint']['target_allowed']) {
                throw new \BCC\Trust\Onchain\Services\RelationshipRefusal('membership_not_found', 404);
            }
            return $member;
        }
        public static function membership(int $actor, int $page, int $id): array { self::resultGate(); return ['membership_id' => $id, 'user' => ['user_id' => 22]]; }
        private static function resultGate(): void
        {
            if ($GLOBALS['team_endpoint']['fail_after_write'] && $GLOBALS['team_endpoint']['writes'] !== []) {
                throw new \RuntimeException('private result failure');
            }
        }
        public static function invites(int $actor, int $before, int $limit): array { $GLOBALS['team_endpoint']['reads'][] = ['invites', $actor, $before, $limit]; return ['items' => [], 'pagination' => ['next_cursor' => null, 'has_more' => false]]; }
        public static function activeTeams(int $actor, int $before, int $limit): array { $GLOBALS['team_endpoint']['reads'][] = ['activeTeams', $actor, $before, $limit]; return ['items' => [], 'pagination' => ['next_cursor' => null, 'has_more' => false]]; }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository { public static function teamMembershipStrict(int $id): ?array { return $GLOBALS['team_endpoint']['member']; } }
}

namespace BCC\Trust\Onchain\Services {
    final class ValidatorStepUpService
    {
        public static function start(\WP_REST_Request $request, int $actor, string $action, int $page, int $target, string $role): array
        {
            $GLOBALS['team_endpoint']['starts'][] = [$request->get_param('current_password'), $request->get_param('wallet_address'), $actor, $action, $page, $target, $role];
            return $GLOBALS['team_endpoint']['step_result'];
        }
    }
    final class ValidatorTeamService
    {
        public const ACTION_ADD = 'add_team_member';
        public const ACTION_REMOVE = 'remove_team_member';
        public const ACTION_RECONFIRM = 'reconfirm_team_member';
        public const ACTION_CHANGE_PERMISSIONS = 'change_team_permissions';
        private static function write(string $method, array $arguments): array { $GLOBALS['team_endpoint']['writes'][] = [$method, ...$arguments]; return $GLOBALS['team_endpoint']['write_result']; }
        public static function inviteByMember(int $actor, int $page, int $target, string $role, ?string $step): array { return self::write('invite', func_get_args()); }
        public static function removeByMember(int $actor, int $page, int $id, ?string $step): array { return self::write('remove', func_get_args()); }
        public static function reconfirm(int $actor, int $page, int $id, ?string $step): array { return self::write('reconfirm', func_get_args()); }
        public static function leave(int $actor, int $page): array { return self::write('leave', func_get_args()); }
        public static function setVisibility(int $actor, int $page, bool $show): array { return self::write('visibility', func_get_args()); }
        public static function changePermissions(int $actor, int $page, mixed $grid, ?string $step): array { return self::write('permissions', func_get_args()); }
        public static function revert(int $actor, int $page, int $id): array { return self::write('revert', func_get_args()); }
        public static function accept(int $actor, int $id): array { return self::write('accept', func_get_args()); }
        public static function decline(int $actor, int $id): array { return self::write('decline', func_get_args()); }
    }
}
