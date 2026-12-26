<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\ValidatorTeamReadService;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy as Policy;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamReadServiceTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-team-read-stubs.php';
        require_once __DIR__ . '/../../app/Domain/Core/Services/ValidatorTeamReadService.php';
        $GLOBALS['team_reads'] = ['hidden' => [], 'hidden_names' => [22], 'pages' => [10 => ['page_id' => 10, 'title' => 'Example', 'slug' => 'example']],
            'validator' => true, 'place' => ['role' => 'operator', 'reconfirmed' => true], 'places' => [], 'place_calls' => [], 'place_failure' => false, 'eligible' => true,
            'settings' => [], 'binding_calls' => [], 'members' => [self::member(40, 22, 'administrator', 'active'), self::member(41, 23, 'representative', 'invited')],
            'events' => [], 'recovery_result' => null, 'revertable_calls' => [], 'privacy_prime' => [], 'cache_users' => [], 'meta_cache' => [], 'user_calls' => [],
            'user_read_failure' => false, 'invites' => [], 'active_teams' => [], 'list_calls' => [],
            'users' => [7 => ['handle' => 'owner', 'display_name' => 'u_owner', 'user_login' => 'u_owner'],
                22 => ['handle' => 'member-a', 'display_name' => 'Private name', 'user_login' => 'private-login'],
                23 => ['handle' => 'member-b', 'display_name' => 'Member B', 'user_login' => 'private-login-b']],
            'permissions' => ['ok' => true, 'roles' => Policy::DEFAULTS, 'defaults' => Policy::DEFAULTS,
                'locked' => Policy::LOCKED, 'updated_at' => '2026-01-01 12:00:00', 'updated_by' => 7]];
    }

    private static function member(int $id, int $user, string $role, string $status): array
    {
        return ['membership_id' => $id, 'page_id' => 10, 'user_id' => $user, 'role' => $role, 'status' => $status,
            'invited_by' => 7, 'added_by_staff' => false, 'created_at' => '2026-01-01 00:00:00',
            'invite_expires_at' => '2026-01-08 00:00:00', 'accepted_at' => $status === 'active' ? '2026-01-02 00:00:00' : null,
            'show_publicly' => false, 'reconfirmed' => true];
    }

    public function testOwnerSeesLiveTeamAndExplicitPolicyActionsWithBatchedPrivateSafeNames(): void
    {
        $view = ValidatorTeamReadService::team(7, 10);
        self::assertSame(['role' => 'owner', 'membership_id' => null, 'show_publicly' => null], $view['viewer']);
        self::assertSame(['active', 'pending'], array_column($view['items'], 'status'));
        self::assertSame('@member-a', $view['items'][0]['user']['display_name']);
        self::assertSame('owner', $view['items'][0]['added_by']['display_name']);
        self::assertSame('2026-01-01T00:00:00Z', $view['items'][0]['invited_at']);
        self::assertCount(1, $GLOBALS['team_reads']['user_calls']);
        self::assertCount(1, $GLOBALS['team_reads']['privacy_prime']);
        self::assertCount(1, $GLOBALS['team_reads']['cache_users']);
        foreach (['invite_administrator', 'invite_representative', 'leave', 'set_visibility'] as $key) {
            self::assertSame(['allowed', 'unlock_hint', 'reason_code'], array_keys($view['can'][$key]));
        }
        self::assertTrue($view['can']['invite_administrator']['allowed']);
        self::assertSame(['status' => 'available', 'items' => []], $view['recovery']);
        self::assertArrayNotHasKey('revertable', $view);
        self::assertFalse($view['can']['leave']['allowed']);
        self::assertSame('role_not_allowed', $view['can']['leave']['reason_code']);
        self::assertStringNotContainsString('private-login', json_encode($view, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Private name', json_encode($view, JSON_THROW_ON_ERROR));
    }

    public function testRepresentativeSeesOnlyActiveRosterAndNeverReadsOwnerUndoHistory(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => 'representative', 'reconfirmed' => true];
        $GLOBALS['team_reads']['members'][0]['role'] = 'representative';
        $view = ValidatorTeamReadService::team(22, 10);
        self::assertCount(1, $view['items']);
        self::assertSame(['role' => 'representative', 'membership_id' => 40, 'show_publicly' => false], $view['viewer']);
        self::assertSame('Private name', $view['items'][0]['user']['display_name']);
        self::assertSame(['status' => 'not_applicable', 'items' => null], $view['recovery']);
        self::assertSame([], $GLOBALS['team_reads']['revertable_calls']);
        self::assertTrue($view['can']['leave']['allowed']);
        self::assertFalse($view['can']['invite_administrator']['allowed']);
    }

    public function testStaffAddedTeamMemberKeepsGenericAttributionWithoutFetchingStaffIdentity(): void
    {
        $this->staffAddedMember();
        $view = ValidatorTeamReadService::team(7, 10);
        self::assertTrue($view['items'][0]['added_by_staff']);
        self::assertNull($view['items'][0]['added_by']);
        self::assertSame([[22]], $GLOBALS['team_reads']['user_calls']);
        self::assertSame([[22]], $GLOBALS['team_reads']['privacy_prime']);
        self::assertSame([[22]], $GLOBALS['team_reads']['cache_users']);
    }

    public function testStaffAddedMembershipReadbackIsGenericAndNormalInviterStillHasAReference(): void
    {
        $this->staffAddedMember();
        $member = ValidatorTeamReadService::membership(7, 10, 40);
        self::assertTrue($member['added_by_staff']);
        self::assertNull($member['added_by']);
        self::assertSame([[22]], $GLOBALS['team_reads']['user_calls']);
        $GLOBALS['team_reads']['members'][0]['added_by_staff'] = false;
        $member = ValidatorTeamReadService::membership(7, 10, 40);
        self::assertSame(8, $member['added_by']['user_id']);
        self::assertSame([22, 8], $GLOBALS['team_reads']['user_calls'][1]);
    }

    public function testStaffInvitesKeepGenericAttributionWithoutFetchingStaffIdentity(): void
    {
        $this->staffAddedMember();
        $GLOBALS['team_reads']['invites'] = [['membership_id' => 40, 'page_id' => 10, 'role' => 'representative',
            'invited_by' => 8, 'added_by_staff' => true, 'invited_at' => '2026-01-01 00:00:00', 'expires_at' => '2026-01-08 00:00:00']];
        $view = ValidatorTeamReadService::invites(22, 0, 25);
        self::assertTrue($view['items'][0]['added_by_staff']);
        self::assertNull($view['items'][0]['invited_by']);
        self::assertSame([], $GLOBALS['team_reads']['user_calls']);
        self::assertSame([], $GLOBALS['team_reads']['privacy_prime']);
        self::assertSame([], $GLOBALS['team_reads']['cache_users']);
    }

    public function testStaffAccountCanStillAppearAsAnIndependentTeamSubject(): void
    {
        $this->staffAddedMember();
        $GLOBALS['team_reads']['members'][] = self::member(41, 8, 'representative', 'active');
        $view = ValidatorTeamReadService::team(7, 10);
        self::assertNull($view['items'][0]['added_by']);
        self::assertSame(8, $view['items'][1]['user']['user_id']);
        self::assertSame(7, $view['items'][1]['added_by']['user_id']);
        self::assertSame([[22, 8, 7]], $GLOBALS['team_reads']['user_calls']);
    }

    private function staffAddedMember(): void
    {
        // The canonical staff producer retains the actual actor in invited_by.
        $member = self::member(40, 22, 'administrator', 'active');
        $member['invited_by'] = 8;
        $member['added_by_staff'] = true;
        $GLOBALS['team_reads']['members'] = [$member];
        $GLOBALS['team_reads']['users'][8] = ['handle' => 'staff-account', 'display_name' => 'Staff account', 'user_login' => 'staff-login'];
    }

    public function testPendingOnlyViewerDoesNotGetAReadGrant(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => null, 'reconfirmed' => false];
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('forbidden');
        try { ValidatorTeamReadService::team(23, 10); }
        finally { self::assertSame([], $GLOBALS['team_reads']['user_calls']); }
    }

    public function testUnreadableAuthorityCannotBecomeAnEmptyTeam(): void
    {
        $GLOBALS['team_reads']['place_failure'] = true;
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadService::team(7, 10);
    }

    public function testUnreadableSettingsCannotBecomeDefaultsOrAnEmptyTeam(): void
    {
        $GLOBALS['team_reads']['settings'] = null;
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadService::team(7, 10);
    }

    public function testMissingRequiredMemberAccountFailsWhileDeletedInviterIsNullable(): void
    {
        unset($GLOBALS['team_reads']['users'][7]);
        $view = ValidatorTeamReadService::team(7, 10);
        self::assertNull($view['items'][0]['added_by']);
        unset($GLOBALS['team_reads']['users'][22]);
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadService::team(7, 10);
    }

    public function testAccountReadFailureIsNotRepresentedAsDeletedAccount(): void
    {
        $GLOBALS['team_reads']['user_read_failure'] = true;
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadService::team(7, 10);
    }

    public function testPasswordHintsAndReconfirmStateComeFromCanonicalPolicy(): void
    {
        $grid = Policy::DEFAULTS;
        foreach (Policy::DELEGATOR_REACHING as $power) {
            $grid['administrator'][$power] = false;
            $grid['representative'][$power] = false;
        }
        $GLOBALS['team_reads']['settings'] = $grid;
        $GLOBALS['team_reads']['members'][0]['reconfirmed'] = false;
        $view = ValidatorTeamReadService::team(7, 10);
        self::assertSame(['administrator' => true, 'representative' => false], $view['requires_password_to_invite']);
        self::assertFalse($view['items'][0]['needs_reconfirm']);
        $GLOBALS['team_reads']['settings']['administrator']['publish_announcements'] = true;
        self::assertTrue(ValidatorTeamReadService::team(7, 10)['items'][0]['needs_reconfirm']);
    }

    public function testRoleDominanceAndReconfirmationAreNotDerivedFromRoleLabels(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => 'administrator', 'reconfirmed' => false];
        $view = ValidatorTeamReadService::team(22, 10);
        self::assertFalse($view['can']['publish_announcements']);
        self::assertFalse($view['can']['invite_representative']['allowed']);
        self::assertTrue($view['can']['remove']['representative']['allowed']);
        self::assertFalse($view['can']['remove']['administrator']['allowed']);
    }

    public function testUndoProjectionWhitelistsOnlySafeSummaryAndActorRef(): void
    {
        $GLOBALS['team_reads']['events'] = [['event_id' => 80, 'seq' => 81, 'action' => 'team_member_invited',
            'created_at' => '2026-01-03 00:00:00', 'actor_user_id' => 22, 'subject_user_id' => 23,
            'membership_id' => 41, 'role' => 'representative', 'payload' => ['private' => 'never serialize']]];
        $event = ValidatorTeamReadService::team(7, 10)['recovery']['items'][0];
        self::assertSame(['event_id', 'kind', 'actor', 'at', 'summary'], array_keys($event));
        self::assertSame('team_member_added', $event['kind']);
        self::assertSame('@member-a', $event['actor']['display_name']);
        self::assertSame('Invited a representative.', $event['summary']);
        self::assertArrayNotHasKey('subject_user_id', $event);
        self::assertArrayNotHasKey('payload', $event);
        $GLOBALS['team_reads']['events'][0]['actor_user_id'] = 99;
        self::assertNull(ValidatorTeamReadService::team(7, 10)['recovery']['items'][0]['actor']);
    }

    public function testPermissionsRequireExplicitEditTripleAndSanitizeEditor(): void
    {
        $view = ValidatorTeamReadService::permissions(7, 10);
        self::assertSame(['allowed' => true, 'unlock_hint' => null, 'reason_code' => null], $view['can']['edit_permissions']);
        self::assertSame(Policy::DELEGABLE, array_column($view['powers'], 'key'));
        self::assertSame(Policy::LOCKED, array_column($view['locked'], 'key'));
        self::assertSame('owner', $view['updated_by']['display_name']);
        self::assertSame('2026-01-01T12:00:00Z', $view['updated_at']);
        $GLOBALS['team_reads']['permissions'] = ['ok' => false, 'reason' => 'forbidden', 'status' => 403];
        $this->expectException(RelationshipRefusal::class);
        ValidatorTeamReadService::permissions(22, 10);
    }

    public function testHiddenPageCannotBeOpenedThroughTeamAuthority(): void
    {
        $GLOBALS['team_reads']['hidden'] = [10];
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('not_a_validator_page');
        ValidatorTeamReadService::team(7, 10);
    }

    public function testPaginationAdvancesByRawRowsWhenPrivacyFiltersEveryItem(): void
    {
        $GLOBALS['team_reads']['hidden'] = [10];
        $GLOBALS['team_reads']['active_teams'] = [
            ['membership_id' => 40, 'page_id' => 10, 'role' => 'representative'],
            ['membership_id' => 39, 'page_id' => 10, 'role' => 'administrator'],
        ];
        self::assertSame(['items' => [], 'pagination' => ['next_cursor' => '40', 'has_more' => true]], ValidatorTeamReadService::activeTeams(7, 0, 1));
        self::assertSame([['teams', 7, 0, 1]], $GLOBALS['team_reads']['list_calls']);
        self::assertSame([], $GLOBALS['team_reads']['user_calls']);
    }

    public function testInviteProjectionHasPageAndSafeInviterWithoutOwnerOrWalletFields(): void
    {
        $GLOBALS['team_reads']['invites'] = [['membership_id' => 40, 'page_id' => 10, 'role' => 'representative',
            'invited_by' => 22, 'added_by_staff' => false, 'invited_at' => '2026-01-01 00:00:00', 'expires_at' => '2026-01-08 00:00:00']];
        $view = ValidatorTeamReadService::invites(7, 0, 25);
        self::assertSame('@member-a', $view['items'][0]['invited_by']['display_name']);
        self::assertSame(['membership_id', 'page', 'role', 'invited_by', 'added_by_staff', 'invited_at', 'expires_at'], array_keys($view['items'][0]));
        self::assertSame(['next_cursor' => null, 'has_more' => false], $view['pagination']);
        self::assertSame(['page_id' => 10, 'title' => 'Example', 'slug' => 'example'], $view['items'][0]['page']);
    }

    public function testMalformedDateDoesNotEscapeAsUnvalidatedPrivateDto(): void
    {
        $GLOBALS['team_reads']['members'][0]['created_at'] = '2026-02-30 00:00:00';
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadService::team(7, 10);
    }

    public function testRefreshedMembershipCannotDiscloseAfterViewerLosesTheirRole(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => null, 'reconfirmed' => false];
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('forbidden');
        try { ValidatorTeamReadService::membership(7, 10, 40); }
        finally { self::assertSame([], $GLOBALS['team_reads']['user_calls']); }
    }

    public function testSaturatedRosterReadCannotBecomeAnIncompleteTeam(): void
    {
        $GLOBALS['team_reads']['members'] = array_fill(0, 200, self::member(40, 22, 'administrator', 'active'));
        $this->expectException(RepositoryReadFailure::class);
        ValidatorTeamReadService::team(7, 10);
    }

    public function testUnavailableRecoveryLeavesManagementUsableWithoutFalseEmptyHistory(): void
    {
        foreach (['unavailable', 'busy'] as $reason) {
            $GLOBALS['team_reads']['recovery_result'] = ['ok' => false, 'reason' => $reason, 'status' => 503];
            $view = ValidatorTeamReadService::team(7, 10);
            self::assertCount(2, $view['items']);
            self::assertTrue($view['can']['invite_administrator']['allowed']);
            self::assertSame(['status' => 'unavailable', 'items' => null], $view['recovery']);
            self::assertArrayNotHasKey('revertable', $view);
        }
        self::assertCount(4, $GLOBALS['team_reads']['place_calls']);
    }

    public function testRecoveryForbiddenCannotBeMaskedAsPartialSuccess(): void
    {
        $GLOBALS['team_reads']['recovery_result'] = ['ok' => false, 'reason' => 'forbidden', 'status' => 403];
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('forbidden');
        ValidatorTeamReadService::team(7, 10);
    }

    public function testUnavailableRecoveryMustRevalidateCurrentOwnerBeforePartialSuccess(): void
    {
        $GLOBALS['team_reads']['recovery_result'] = ['ok' => false, 'reason' => 'unavailable', 'status' => 503];
        $GLOBALS['team_reads']['places'] = [['role' => 'operator', 'reconfirmed' => true], ['role' => 'administrator', 'reconfirmed' => true]];
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('forbidden');
        try { ValidatorTeamReadService::team(7, 10); }
        finally { self::assertSame([], $GLOBALS['team_reads']['user_calls']); }
    }

    public function testMemberPreflightRequiresALiveRole(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => null, 'reconfirmed' => false];
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('forbidden');
        ValidatorTeamReadService::authorizeMember(7, 10);
    }

    public function testLeavingAsksForTheMembershipNotForAPlace(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => null, 'reconfirmed' => false];
        ValidatorTeamReadService::authorizeLeaving(22, 10);
        self::assertSame([], $GLOBALS['team_reads']['place_calls'], 'who owns the page is not asked');

        foreach ([23 => 'an invitation is no membership', 7 => 'nobody of the team'] as $viewer => $what) {
            try {
                ValidatorTeamReadService::authorizeLeaving($viewer, 10);
                self::fail($what);
            } catch (RelationshipRefusal $e) {
                self::assertSame(['forbidden', 403], [$e->reason, $e->status], $what);
            }
        }

        $GLOBALS['team_reads']['eligible'] = false;
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('forbidden');
        ValidatorTeamReadService::authorizeLeaving(22, 10);
    }

    public function testMemberPreflightRequiresCurrentEligibility(): void
    {
        $GLOBALS['team_reads']['eligible'] = false;
        $this->expectException(RelationshipRefusal::class);
        $this->expectExceptionMessage('forbidden');
        ValidatorTeamReadService::authorizeMember(7, 10);
    }

    #[DataProvider('targetActions')]
    public function testTargetBindingDeniesNoPowerBeforeAnyMembershipRead(string $action): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => 'representative', 'reconfirmed' => true];
        foreach ([40, 99] as $id) {
            $this->assertTargetBindingRefusal($id, $action, 'role_not_allowed', 409);
        }
        self::assertSame([], $GLOBALS['team_reads']['binding_calls']);
    }

    #[DataProvider('targetActions')]
    public function testRepresentativeManagerBindingIncludesPendingRepresentativesOnly(string $action): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => 'representative', 'reconfirmed' => true];
        $GLOBALS['team_reads']['settings'] = Policy::DEFAULTS;
        $GLOBALS['team_reads']['settings']['representative']['manage_representatives'] = true;
        self::assertSame(41, ValidatorTeamReadService::bindingForAction(22, 10, 41, $action)['membership_id']);
        $this->assertTargetBindingRefusal(40, $action, 'membership_not_found', 404);
        $this->assertTargetBindingRefusal(99, $action, 'membership_not_found', 404);
        self::assertSame([41, 40, 99], $GLOBALS['team_reads']['binding_calls']);
    }

    #[DataProvider('targetActions')]
    public function testOwnerBindingPreservesBothCanonicalTargetRoles(string $action): void
    {
        self::assertSame(40, ValidatorTeamReadService::bindingForAction(7, 10, 40, $action)['membership_id']);
        self::assertSame(41, ValidatorTeamReadService::bindingForAction(7, 10, 41, $action)['membership_id']);
    }

    public function testReconfirmBindingUsesCanonicalDominanceAndReconfirmationWhileRemoveStillWorks(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => 'administrator', 'reconfirmed' => false];
        $this->assertTargetBindingRefusal(41, 'reconfirm_team_member', 'role_not_allowed', 409);
        self::assertSame([], $GLOBALS['team_reads']['binding_calls']);
        self::assertSame(41, ValidatorTeamReadService::bindingForAction(22, 10, 41, 'remove_team_member')['membership_id']);
        $GLOBALS['team_reads']['place']['reconfirmed'] = true;
        $GLOBALS['team_reads']['settings'] = Policy::DEFAULTS;
        $GLOBALS['team_reads']['settings']['administrator']['publish_announcements'] = false;
        $this->assertTargetBindingRefusal(41, 'reconfirm_team_member', 'role_not_allowed', 409);
        self::assertSame([41], $GLOBALS['team_reads']['binding_calls']);
        $GLOBALS['team_reads']['settings']['administrator']['publish_announcements'] = true;
        self::assertSame(41, ValidatorTeamReadService::bindingForAction(22, 10, 41, 'reconfirm_team_member')['membership_id']);
    }

    public function testTargetBindingFailsClosedBeforeReadingMembershipWhenSettingsAreUnavailable(): void
    {
        $GLOBALS['team_reads']['settings'] = null;
        $this->expectException(RepositoryReadFailure::class);
        try { ValidatorTeamReadService::bindingForAction(7, 10, 40, 'remove_team_member'); }
        finally { self::assertSame([], $GLOBALS['team_reads']['binding_calls']); }
    }

    public function testTargetBindingCannotBypassLiveMemberAuthority(): void
    {
        $GLOBALS['team_reads']['place'] = ['role' => null, 'reconfirmed' => false];
        $this->assertTargetBindingRefusal(40, 'remove_team_member', 'forbidden', 403);
        self::assertSame([], $GLOBALS['team_reads']['binding_calls']);
    }

    public static function targetActions(): array
    {
        return [['remove_team_member'], ['reconfirm_team_member']];
    }

    private function assertTargetBindingRefusal(int $membershipId, string $action, string $reason, int $status): void
    {
        try {
            ValidatorTeamReadService::bindingForAction(22, 10, $membershipId, $action);
            self::fail('Expected a canonical target refusal.');
        } catch (RelationshipRefusal $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($status, $e->status);
        }
    }
}
