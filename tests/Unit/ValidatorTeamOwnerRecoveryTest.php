<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\ValidatorTeamService as Team;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real team lifecycle decisions over isolated storage/lock doubles; SQL and transaction fidelity run in integration CI. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamOwnerRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/validator-team-owner-stubs.php';
        $GLOBALS['team_owner'] = [
            'owner' => 1, 'locked' => false, 'settings' => [], 'events' => [], 'members' => [],
            'single_reads' => 0, 'bulk_reads' => 0, 'read_failed' => false, 'audit' => [], 'hooks' => [],
            'blocked' => false, 'block_pairs' => [], 'ineligible' => [],
            'append_fail_on' => null,
        ];
        $GLOBALS['team_owner']['members'][40] = self::member();
    }

    private static function member(array $change = []): array
    {
        return array_replace([
            'membership_id' => 40, 'user_id' => 4, 'page_id' => 10, 'role' => 'representative',
            'status' => 'active', 'reconfirmed' => true, 'show_publicly' => true, 'added_by_staff' => false,
            'invited_by' => 2, 'accepted_at' => gmdate('Y-m-d H:i:s'), 'invite_expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
        ], $change);
    }

    private static function event(string $action = 'team_member_invited', array $payload = [], array $change = []): object
    {
        return (object) array_replace([
            'id' => '100', 'seq' => '100', 'created_at' => gmdate('Y-m-d H:i:s', time() - 60),
            'action' => $action, 'page_id' => '10', 'subject_user_id' => '4',
            'actor_user_id' => '2', 'actor_kind' => 'member',
            'payload' => json_encode(array_replace([
                'membership_id' => 40, 'actor_role' => 'administrator', 'role' => 'representative', 'reason' => 'removed',
                'prev' => ['role' => 'representative', 'status' => 'active'],
                'new' => ['role' => 'representative', 'status' => $action === 'team_member_removed' ? 'revoked' : 'invited'],
            ], $payload), JSON_THROW_ON_ERROR),
        ], $change);
    }

    public function testAnOwnerCanUndoATeamInvitationOnceAndTheMemberIsRemoved(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event()];
        self::assertTrue(Team::revert(1, 10, 100)['ok']);
        self::assertSame('revoked', $GLOBALS['team_owner']['members'][40]['status']);
        $last = end($GLOBALS['team_owner']['events']);
        self::assertSame(100, json_decode($last->payload, true)['reverts_event_id']);
        self::assertSame(['ok' => false, 'reason' => 'not_revertable', 'status' => 409], Team::revert(1, 10, 100));
    }

    public function testUndoingRemovalReusesTheMembershipAsAPendingUnconfirmedInvite(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event('team_member_removed')];
        $GLOBALS['team_owner']['members'][40] = self::member(['status' => 'revoked']);
        self::assertTrue(Team::revert(1, 10, 100)['ok']);
        self::assertCount(1, $GLOBALS['team_owner']['members']);
        self::assertSame('invited', $GLOBALS['team_owner']['members'][40]['status']);
        self::assertFalse($GLOBALS['team_owner']['members'][40]['reconfirmed']);
        self::assertFalse($GLOBALS['team_owner']['members'][40]['show_publicly']);
    }

    public function testTheListAndWriteRejectLaterMembershipChanges(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event(), self::event('team_member_removed', [], ['id' => '101', 'seq' => '101'])];
        self::assertSame([], Team::revertable(1, 10)['items']);
        self::assertSame(['ok' => false, 'reason' => 'revert_stale', 'status' => 409], Team::revert(1, 10, 100));
        self::assertSame('active', $GLOBALS['team_owner']['members'][40]['status']);
    }

    public function testAcceptanceVisibilityAndReconfirmationDoNotInvalidateAnInvitationUndo(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event()];
        foreach (['team_invite_accepted', 'team_visibility_changed', 'team_member_reconfirmed'] as $i => $action) {
            $GLOBALS['team_owner']['events'][] = self::event($action, [], ['id' => (string) (101 + $i), 'seq' => (string) (101 + $i)]);
        }
        self::assertCount(1, Team::revertable(1, 10)['items']);
        self::assertTrue(Team::revert(1, 10, 100)['ok']);
    }

    public function testUnknownHistoricalActorRolesStaffLeavesOwnersAndExpiredEventsAreNotRevertable(): void
    {
        $cases = [
            self::event(payload: ['actor_role' => null]),
            self::event(payload: ['actor_role' => 'operator']),
            self::event(payload: ['new' => ['role' => 'representative', 'status' => null]]),
            self::event(change: ['actor_kind' => 'staff']),
            self::event(change: ['actor_user_id' => '1']),
            self::event('team_member_removed', ['reason' => 'left']),
            self::event(change: ['created_at' => gmdate('Y-m-d H:i:s', time() - 31 * 86400)]),
        ];
        foreach ($cases as $event) {
            $GLOBALS['team_owner']['events'] = [$event];
            self::assertSame([], Team::revertable(1, 10)['items']);
            self::assertSame(['ok' => false, 'reason' => 'not_revertable', 'status' => 409], Team::revert(1, 10, 100));
        }
    }

    public function testOnlyTheCurrentOwnerMayReadOrRevertAndUnreadableHistoryIsUnavailable(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event()];
        self::assertSame(['ok' => false, 'reason' => 'forbidden', 'status' => 403], Team::revert(2, 10, 100));
        self::assertSame(['ok' => false, 'reason' => 'forbidden', 'status' => 403], Team::revertable(2, 10));
        $GLOBALS['team_owner']['read_failed'] = true;
        self::assertSame(['ok' => false, 'reason' => 'unavailable', 'status' => 503], Team::revert(1, 10, 100));
        self::assertSame(['ok' => false, 'reason' => 'unavailable', 'status' => 503], Team::revertable(1, 10));
        self::assertSame('active', $GLOBALS['team_owner']['members'][40]['status']);
    }

    public function testListingUsesOneBulkMembershipReadAndNoPerEventReads(): void
    {
        $GLOBALS['team_owner']['members'][50] = self::member(['membership_id' => 50, 'user_id' => 5]);
        $GLOBALS['team_owner']['events'] = [self::event(), self::event(payload: ['membership_id' => 50], change: ['id' => '101', 'seq' => '101', 'subject_user_id' => '5'])];
        self::assertSame([101, 100], array_column(Team::revertable(1, 10)['items'], 'event_id'));
        self::assertSame(1, $GLOBALS['team_owner']['bulk_reads']);
        self::assertSame(0, $GLOBALS['team_owner']['single_reads']);
    }

    public function testTheLockedMembershipMustStillBelongToTheSamePage(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event()];
        $GLOBALS['team_owner']['members'][40]['page_id'] = 11;
        self::assertSame(['ok' => false, 'reason' => 'revert_stale', 'status' => 409], Team::revert(1, 10, 100));
        self::assertSame('active', $GLOBALS['team_owner']['members'][40]['status']);
    }

    public function testAnUndoCascadeAnchorsTheFinalAppendAndKeepsThePrimaryNotificationEvent(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event()];
        $GLOBALS['team_owner']['members'][50] = self::member(['membership_id' => 50, 'user_id' => 5, 'status' => 'invited', 'invited_by' => 4]);
        self::assertTrue(Team::revert(1, 10, 100)['ok']);
        $events = $GLOBALS['team_owner']['events'];
        $primary = $events[1];
        $last = $events[count($events) - 1];
        self::assertSame((int) $last->seq, $GLOBALS['team_owner']['anchor']['seq']);
        self::assertSame((int) $primary->id, $GLOBALS['team_owner']['hooks'][0][8]);
        self::assertNotSame((int) $last->id, $GLOBALS['team_owner']['hooks'][0][8]);
        self::assertSame('revoked', $GLOBALS['team_owner']['members'][50]['status']);
    }

    public function testACascadeAppendFailureKeepsTheOriginalStateAndDoesNotConsumeRecovery(): void
    {
        $GLOBALS['team_owner']['events'] = [self::event()];
        $GLOBALS['team_owner']['members'][50] = self::member(['membership_id' => 50, 'user_id' => 5, 'status' => 'invited', 'invited_by' => 4]);
        $GLOBALS['team_owner']['append_fail_on'] = 'inviter_removed';
        self::assertSame(['ok' => false, 'reason' => 'unavailable', 'status' => 503], Team::revert(1, 10, 100));
        self::assertSame('active', $GLOBALS['team_owner']['members'][40]['status']);
        self::assertSame('invited', $GLOBALS['team_owner']['members'][50]['status']);
        self::assertCount(1, $GLOBALS['team_owner']['events']);
        self::assertSame([], $GLOBALS['team_owner']['hooks']);
        $GLOBALS['team_owner']['append_fail_on'] = null;
        self::assertTrue(Team::revert(1, 10, 100)['ok']);
    }

    public function testRemovingWithUnreadableSettingsIsUnavailableWithoutAnEscalationAudit(): void
    {
        $GLOBALS['team_owner']['members'][20] = self::member(['membership_id' => 20, 'user_id' => 2, 'role' => 'administrator']);
        $GLOBALS['team_owner']['settings'] = null;
        self::assertSame(['ok' => false, 'reason' => 'unavailable', 'status' => 503], Team::removeByMember(2, 10, 40, null));
        self::assertNotContains('validator_team_escalation_refused', $GLOBALS['team_owner']['audit']);
        self::assertSame('active', $GLOBALS['team_owner']['members'][40]['status']);
    }

    public function testInvitingAndRestoringAnInviteRequireAClearEitherDirectionBlockRead(): void
    {
        $GLOBALS['team_owner']['members'][20] = self::member(['membership_id' => 20, 'user_id' => 2, 'role' => 'administrator']);
        $GLOBALS['team_owner']['members'][40] = self::member(['status' => 'revoked']);
        $GLOBALS['team_owner']['events'] = [self::event('team_member_removed')];
        foreach ([true => ['invite_not_possible', 409], 'unknown' => ['unavailable', 503]] as $case => [$reason, $status]) {
            $GLOBALS['team_owner']['blocked'] = $case === 1 ? true : null;
            self::assertSame(['ok' => false, 'reason' => $reason, 'status' => $status], Team::inviteByMember(2, 10, 4, 'representative', 'fixture'));
            self::assertSame(['ok' => false, 'reason' => $reason, 'status' => $status], Team::revert(1, 10, 100));
            self::assertSame('revoked', $GLOBALS['team_owner']['members'][40]['status']);
            self::assertCount(1, $GLOBALS['team_owner']['events']);
        }
    }

    public function testAcceptingRechecksTheInvitersCurrentPowerWithoutCancellingTheInvite(): void
    {
        $GLOBALS['team_owner']['members'][20] = self::member(['membership_id' => 20, 'user_id' => 2, 'role' => 'administrator']);
        $GLOBALS['team_owner']['members'][40] = self::member(['status' => 'invited']);
        $settings = \BCC\Trust\Onchain\Services\PageClaimRolePolicy::DEFAULTS;
        $settings['administrator']['manage_representatives'] = false;
        $GLOBALS['team_owner']['settings'] = $settings;
        self::assertSame(['ok' => false, 'reason' => 'invite_not_possible', 'status' => 409], Team::accept(4, 40));
        self::assertSame('invited', $GLOBALS['team_owner']['members'][40]['status']);
        self::assertSame([], $GLOBALS['team_owner']['events']);
        self::assertSame([], $GLOBALS['team_owner']['hooks']);
    }

    public function testAnAcceptCannotGrantPowersTheInviterNoLongerHolds(): void
    {
        $GLOBALS['team_owner']['members'][20] = self::member(['membership_id' => 20, 'user_id' => 2, 'role' => 'administrator']);
        $GLOBALS['team_owner']['members'][40] = self::member(['status' => 'invited']);
        $settings = \BCC\Trust\Onchain\Services\PageClaimRolePolicy::DEFAULTS;
        $settings['administrator']['edit_profile'] = false;
        $settings['representative']['edit_profile'] = true;
        $GLOBALS['team_owner']['settings'] = $settings;
        self::assertSame(['ok' => false, 'reason' => 'invite_not_possible', 'status' => 409], Team::accept(4, 40));
        self::assertSame('invited', $GLOBALS['team_owner']['members'][40]['status']);
    }

    public function testAnAcceptWithUnreadableSettingsOrBlocksIsUnavailableAndCanBeRetried(): void
    {
        $GLOBALS['team_owner']['members'][20] = self::member(['membership_id' => 20, 'user_id' => 2, 'role' => 'administrator']);
        $GLOBALS['team_owner']['members'][40] = self::member(['status' => 'invited']);
        $GLOBALS['team_owner']['settings'] = null;
        self::assertSame(['ok' => false, 'reason' => 'unavailable', 'status' => 503], Team::accept(4, 40));
        $GLOBALS['team_owner']['settings'] = [];
        $GLOBALS['team_owner']['blocked'] = null;
        self::assertSame(['ok' => false, 'reason' => 'unavailable', 'status' => 503], Team::accept(4, 40));
        self::assertSame('invited', $GLOBALS['team_owner']['members'][40]['status']);
        $GLOBALS['team_owner']['blocked'] = false;
        self::assertTrue(Team::accept(4, 40)['ok']);
        self::assertSame('active', $GLOBALS['team_owner']['members'][40]['status']);
    }
}
