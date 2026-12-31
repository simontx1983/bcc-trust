<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\ValidatorTeamEndpoint;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-team-endpoint-stubs.php';
        require_once __DIR__ . '/../../app/Domain/Core/REST/ValidatorTeamEndpoint.php';
        $GLOBALS['team_endpoint'] = ['actor' => 7, 'routes' => [], 'starts' => [], 'writes' => [], 'reads' => [],
            'page_calls' => [], 'page_failure' => null, 'authorization_calls' => [], 'member_allowed' => true, 'leaving_calls' => [], 'leaving_allowed' => true, 'binding_calls' => [],
            'scope_calls' => [], 'management_allowed' => true, 'target_allowed' => true,
            'rate_calls' => [], 'rate_ok' => true, 'fail_after_write' => false,
            'member' => ['membership_id' => 40, 'page_id' => 10, 'user_id' => 22, 'role' => 'administrator'],
            'step_result' => ['ok' => true, 'step_up_id' => 'opaque-grant', 'expires_in' => 600, 'resend_after' => 0],
            'write_result' => ['ok' => true, 'membership_id' => 40, 'event_id' => 80]];
    }

    private function request(mixed $body = [], array $url = []): \WP_REST_Request
    {
        $request = new \WP_REST_Request('POST');
        $request->json = $body;
        $request->url = $url + ['pageId' => '10', 'membershipId' => '40', 'eventId' => '80'];
        return $request;
    }

    private function assertError(\WP_REST_Response $response, int $status, string $code, ?string $reason = null): void
    {
        self::assertSame($status, $response->get_status());
        self::assertSame($code, $response->get_data()['error']['code']);
        self::assertSame('v1', $response->get_data()['_meta']['version']);
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control']);
        self::assertSame('Authorization, Cookie', $response->get_headers()['Vary']);
        if ($reason !== null) {
            self::assertSame($reason, $response->get_data()['error']['data']['reason']);
        }
    }

    public function testThirteenMethodsAreRegisteredAndAllHandlersAuthenticateFirst(): void
    {
        ValidatorTeamEndpoint::register();
        $methods = 0;
        foreach ($GLOBALS['team_endpoint']['routes'] as $route) {
            foreach (isset($route['methods']) ? [$route] : $route as $entry) {
                $methods++;
                self::assertSame('__return_true', $entry['permission_callback']);
            }
        }
        self::assertSame(13, $methods);
        $GLOBALS['team_endpoint']['actor'] = 0;
        $endpoint = new ValidatorTeamEndpoint();
        foreach (['team', 'permissions', 'invite', 'remove', 'reconfirm', 'leave', 'visibility', 'savePermissions', 'revert', 'invites', 'accept', 'decline', 'activeTeams'] as $method) {
            $this->assertError($endpoint->$method($this->request()), 401, 'bcc_unauthorized');
        }
        self::assertSame([], $GLOBALS['team_endpoint']['page_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['rate_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
    }

    public function testInviteUsesOnlyCurrentActorRoutePageAndJsonPassword(): void
    {
        $request = $this->request(['user_id' => 22, 'role' => 'administrator', 'current_password' => 'json password', 'actor_id' => 99, 'pageId' => 99, 'step_up_id' => 'injected']);
        $request->query = ['current_password' => 'query password', 'wallet_address' => 'query proof', 'pageId' => 99];
        $response = (new ValidatorTeamEndpoint())->invite($request);
        self::assertSame(201, $response->get_status());
        self::assertSame([['json password', null, 7, 'add_team_member', 10, 22, 'administrator']], $GLOBALS['team_endpoint']['starts']);
        self::assertSame([['invite', 7, 10, 22, 'administrator', 'opaque-grant']], $GLOBALS['team_endpoint']['writes']);
        self::assertSame(['membership' => ['membership_id' => 40, 'user' => ['user_id' => 22]]], $response->get_data()['data']);
        self::assertStringNotContainsString('opaque-grant', json_encode($response->get_data(), JSON_THROW_ON_ERROR));
    }

    public function testQueryPasswordCannotSupplyJsonCredentialAndUnknownRoleCannotReachWriter(): void
    {
        $request = $this->request(['current_password' => null]);
        $request->query['current_password'] = 'query password';
        $endpoint = new ValidatorTeamEndpoint();
        $this->assertError($endpoint->reconfirm($request), 422, 'bcc_invalid_request');
        $this->assertError($endpoint->invite($this->request(['user_id' => '22', 'role' => 'representative'])), 422, 'bcc_invalid_request');
        $this->assertError($endpoint->invite($this->request(['user_id' => 22, 'role' => 'owner'])), 422, 'bcc_invalid_request');
        self::assertSame([], $GLOBALS['team_endpoint']['starts']);
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
    }

    public function testRemoveAndReconfirmBindCredentialsToStrictCurrentMembership(): void
    {
        $endpoint = new ValidatorTeamEndpoint();
        foreach (['remove' => 'remove_team_member', 'reconfirm' => 'reconfirm_team_member'] as $method => $action) {
            $response = $endpoint->$method($this->request(['current_password' => 'password', 'user_id' => 99, 'role' => 'representative']));
            self::assertSame(200, $response->get_status());
            self::assertSame(['password', null, 7, $action, 10, 22, 'administrator'], $GLOBALS['team_endpoint']['starts'][array_key_last($GLOBALS['team_endpoint']['starts'])]);
        }
        $GLOBALS['team_endpoint']['member']['page_id'] = 11;
        $this->assertError($endpoint->remove($this->request(['current_password' => 'password'])), 404, 'bcc_not_found');
        self::assertCount(2, $GLOBALS['team_endpoint']['starts']);
        self::assertCount(2, $GLOBALS['team_endpoint']['writes']);
    }

    public function testFullPermissionsGridAndFieldErrorsUseCanonicalWriterAndPasswordBinding(): void
    {
        $endpoint = new ValidatorTeamEndpoint();
        $body = ['roles' => PageClaimRolePolicy::DEFAULTS, 'current_password' => 'password'];
        self::assertSame(200, $endpoint->savePermissions($this->request($body))->get_status());
        self::assertSame([['password', null, 7, 'change_team_permissions', 10, 0, '']], $GLOBALS['team_endpoint']['starts']);
        $body['roles']['representative']['change_permissions'] = true;
        $GLOBALS['team_endpoint']['write_result'] = ['ok' => false, 'reason' => 'invalid_field', 'status' => 422,
            'field' => 'roles.representative.change_permissions'];
        $response = $endpoint->savePermissions($this->request($body));
        $this->assertError($response, 422, 'bcc_invalid_request');
        self::assertSame('roles.representative.change_permissions', $response->get_data()['error']['data']['field']);
        self::assertSame($body['roles'], $GLOBALS['team_endpoint']['writes'][1][3]);
        self::assertCount(2, $GLOBALS['team_endpoint']['writes']);
    }

    public function testVisibilityRequiresRealBooleanAndPreservesFalse(): void
    {
        $endpoint = new ValidatorTeamEndpoint();
        foreach (['false', 0, null, []] as $value) {
            $this->assertError($endpoint->visibility($this->request(['show_publicly' => $value])), 422, 'bcc_invalid_request');
        }
        $response = $endpoint->visibility($this->request(['show_publicly' => false]));
        self::assertSame(['show_publicly' => false], $response->get_data()['data']);
        self::assertSame([['visibility', 7, 10, false]], $GLOBALS['team_endpoint']['writes']);
    }

    public function testHiddenAndUnreadablePagesCannotReachCredentialOrWriter(): void
    {
        foreach (['hidden' => [404, 'bcc_not_found'], 'unavailable' => [503, 'bcc_unavailable']] as $failure => [$status, $code]) {
            $GLOBALS['team_endpoint']['page_failure'] = $failure;
            $this->assertError((new ValidatorTeamEndpoint())->invite($this->request(['user_id' => 22, 'role' => 'administrator', 'current_password' => 'password'])), $status, $code);
        }
        self::assertSame([], $GLOBALS['team_endpoint']['starts']);
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
    }

    /** Leaving asks its own question: a member without a place (nobody owns the page) can still go. */
    public function testLeavingNeedsNoPlaceButStillThePageAndTheMembership(): void
    {
        $endpoint = new ValidatorTeamEndpoint();
        $GLOBALS['team_endpoint']['member_allowed'] = false;
        self::assertSame(['left' => true], $endpoint->leave($this->request())->get_data()['data']);
        self::assertSame([[7, 10]], $GLOBALS['team_endpoint']['page_calls']);
        self::assertSame([[7, 10]], $GLOBALS['team_endpoint']['leaving_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['authorization_calls']);
        $this->assertError($endpoint->visibility($this->request(['show_publicly' => false])), 403, 'bcc_forbidden');

        $GLOBALS['team_endpoint']['leaving_allowed'] = false;
        $this->assertError($endpoint->leave($this->request()), 403, 'bcc_forbidden');
        $GLOBALS['team_endpoint']['page_failure'] = 'hidden';
        $this->assertError($endpoint->leave($this->request()), 404, 'bcc_not_found');
        self::assertCount(1, $GLOBALS['team_endpoint']['writes'], 'only the first request reached the writer');
    }

    public function testOwnInviteScopeCannotBeOverriddenByCallerAndDeclineHasExactResult(): void
    {
        $endpoint = new ValidatorTeamEndpoint();
        $this->assertError($endpoint->accept($this->request(['user_id' => 22])), 404, 'bcc_not_found');
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
        $GLOBALS['team_endpoint']['member']['user_id'] = 7;
        self::assertSame(200, $endpoint->accept($this->request())->get_status());
        self::assertSame(['declined' => true], $endpoint->decline($this->request())->get_data()['data']);
        self::assertSame([['accept', 7, 40], ['decline', 7, 40]], $GLOBALS['team_endpoint']['writes']);
        self::assertSame([], $GLOBALS['team_endpoint']['authorization_calls']);
    }

    public function testCollectionsUseOnlyCurrentUserAndStrictBoundedCursorWithoutWriteBucket(): void
    {
        $request = $this->request();
        $request->query = ['cursor' => '40', 'limit' => '100', 'user_id' => 99];
        $endpoint = new ValidatorTeamEndpoint();
        self::assertSame(200, $endpoint->invites($request)->get_status());
        self::assertSame(200, $endpoint->activeTeams($request)->get_status());
        self::assertSame([['invites', 7, 40, 100], ['activeTeams', 7, 40, 100]], $GLOBALS['team_endpoint']['reads']);
        self::assertSame([], $GLOBALS['team_endpoint']['rate_calls']);
        foreach ([['limit' => '101'], ['cursor' => '040'], ['cursor' => str_repeat('9', 40)], ['limit' => []]] as $query) {
            $request->query = $query;
            $this->assertError($endpoint->invites($request), 422, 'bcc_invalid_request');
        }
        self::assertCount(2, $GLOBALS['team_endpoint']['reads']);
    }

    public function testDefaultWriteBucketPreservesRetryAfterAndDeniesBeforeWriter(): void
    {
        $GLOBALS['team_endpoint']['rate_ok'] = false;
        $response = (new ValidatorTeamEndpoint())->leave($this->request());
        $this->assertError($response, 429, 'bcc_rate_limited');
        self::assertSame(17, $response->get_data()['error']['data']['retry_after']);
        self::assertSame('17', $response->get_headers()['Retry-After']);
        self::assertSame(['validator_team_write'], $GLOBALS['team_endpoint']['rate_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
    }

    public function testCommittedWritesDoNotBecomeOrdinaryFailuresWhenRefreshedResultFails(): void
    {
        $GLOBALS['team_endpoint']['fail_after_write'] = true;
        $endpoint = new ValidatorTeamEndpoint();
        foreach (['invite' => ['user_id' => 22, 'role' => 'representative'],
            'reconfirm' => ['current_password' => 'password'],
            'savePermissions' => ['roles' => PageClaimRolePolicy::DEFAULTS, 'current_password' => 'password']] as $method => $body) {
            $response = $endpoint->$method($this->request($body));
            $this->assertError($response, 503, 'bcc_unavailable', 'result_unavailable');
            self::assertTrue($response->get_data()['error']['data']['committed']);
        }
        self::assertCount(3, $GLOBALS['team_endpoint']['writes']);
    }

    #[DataProvider('refusals')]
    public function testServiceRefusalsHaveClosedPublicMappings(string $reason, int $status, string $code, ?string $publicReason): void
    {
        $GLOBALS['team_endpoint']['write_result'] = ['ok' => false, 'reason' => $reason, 'status' => $status];
        $response = (new ValidatorTeamEndpoint())->leave($this->request());
        $this->assertError($response, $status, $code, $publicReason);
        self::assertStringNotContainsString('private', json_encode($response->get_data(), JSON_THROW_ON_ERROR));
    }

    public static function refusals(): array
    {
        return [['forbidden', 403, 'bcc_forbidden', null], ['credential_invalid', 403, 'bcc_forbidden', 'credential_invalid'],
            ['step_up_invalid', 403, 'bcc_step_up_failed', 'mismatch'], ['password_required', 422, 'bcc_invalid_request', null],
            ['password_not_set', 422, 'bcc_invalid_request', null], ['password_unknown', 403, 'bcc_forbidden', 'credential_invalid'],
            ['membership_not_found', 404, 'bcc_not_found', null], ['invite_not_possible', 409, 'bcc_conflict', 'invite_not_possible'],
            ['revert_stale', 409, 'bcc_conflict', 'revert_stale'], ['not_revertable', 409, 'bcc_conflict', 'not_revertable'],
            ['unavailable', 503, 'bcc_unavailable', null], ['private_unknown_failure', 503, 'bcc_unavailable', null]];
    }

    #[DataProvider('memberWrites')]
    public function testTeamWriteAuthorizationIsConsistentBeforeTargetLookup(string $method, int $membershipId): void
    {
        $GLOBALS['team_endpoint']['member_allowed'] = false;
        $request = $this->request(['current_password' => 'password'], ['membershipId' => (string) $membershipId]);
        $this->assertError((new ValidatorTeamEndpoint())->$method($request), 403, 'bcc_forbidden');
        self::assertSame([[7, 10]], $GLOBALS['team_endpoint']['authorization_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['binding_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['scope_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['starts']);
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
    }

    #[DataProvider('memberWrites')]
    public function testNoManagementPowerDeniesBeforeTargetBindingCredentialsAndWriter(string $method, int $membershipId): void
    {
        $GLOBALS['team_endpoint']['management_allowed'] = false;
        $request = $this->request(['current_password' => 'password'], ['membershipId' => (string) $membershipId]);
        $this->assertError((new ValidatorTeamEndpoint())->$method($request), 409, 'bcc_conflict', 'role_not_allowed');
        self::assertSame([[7, 10]], $GLOBALS['team_endpoint']['authorization_calls']);
        self::assertSame([[7, 10, $membershipId, $method . '_team_member']], $GLOBALS['team_endpoint']['scope_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['binding_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['starts']);
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
    }

    #[DataProvider('memberWrites')]
    public function testTargetOutsideActionScopeUsesMissingResponseBeforeCredentialsOrWriter(string $method, int $membershipId): void
    {
        $GLOBALS['team_endpoint']['target_allowed'] = false;
        $request = $this->request(['current_password' => 'password'], ['membershipId' => (string) $membershipId]);
        $this->assertError((new ValidatorTeamEndpoint())->$method($request), 404, 'bcc_not_found');
        self::assertSame([[10, $membershipId]], $GLOBALS['team_endpoint']['binding_calls']);
        self::assertSame([], $GLOBALS['team_endpoint']['starts']);
        self::assertSame([], $GLOBALS['team_endpoint']['writes']);
    }

    #[DataProvider('targetMethods')]
    public function testAllowedPendingRepresentativeStillReachesCanonicalWriter(string $method): void
    {
        $GLOBALS['team_endpoint']['member']['role'] = 'representative';
        $GLOBALS['team_endpoint']['member']['status'] = 'invited';
        $response = (new ValidatorTeamEndpoint())->$method($this->request(['current_password' => 'password']));
        self::assertSame(200, $response->get_status());
        self::assertSame([['password', null, 7, $method . '_team_member', 10, 22, 'representative']], $GLOBALS['team_endpoint']['starts']);
        self::assertSame([[$method, 7, 10, 40, 'opaque-grant']], $GLOBALS['team_endpoint']['writes']);
    }

    public static function targetMethods(): array
    {
        return [['remove'], ['reconfirm']];
    }

    public static function memberWrites(): array
    {
        return [['remove', 40], ['remove', 99], ['reconfirm', 40], ['reconfirm', 99]];
    }
}
