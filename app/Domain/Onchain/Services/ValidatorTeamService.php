<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\ValueObjects\ClaimStatus;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The writer of validator page TEAMS: administrators and representatives a
 * page's owner (or staff) invites, who accept, decline, leave or are
 * removed.
 *
 * ## The rules this class holds
 *
 *  - ONE lock order with the owner writes: every change runs inside
 *    ValidatorRelationshipLocks::underLocks() (vrl → validator claim lock →
 *    the page's claim lock → one transaction), so a team change can never
 *    interleave with an owner link, end or wallet claim on the same page.
 *  - Every decision is PageClaimRolePolicy's, made inside the transaction on
 *    LIVE reads (C-b): the viewer's place on the page (placeOnPage()) and the
 *    page's settings, both fail-closed. An invite holds no role.
 *  - Team rows are written only through ClaimRepository's team writers,
 *    which never upsert (C-a): an owner is never demoted, and an owner row
 *    that ended never becomes a team row.
 *  - Inviting an administrator, and inviting into a role that reaches the
 *    validator's delegators, needs the inviter's password; so does removing
 *    an administrator. The password arrives as a password-only step-up
 *    grant bound to (actor, action, page, member, role), spent in the same
 *    transaction. `reconfirmed` is set only by such a grant (C-c).
 *  - Staff act under D3: never on a page whose owner is proven by a wallet
 *    or key, or by an unknown method (`wallet_owner_present`). A staff add
 *    is an invite like any other; the member still accepts it.
 *  - A team member refused an action of the owner's (an administrator
 *    adding an administrator, a representative managing representatives) is
 *    refused AND audited.
 *  - Every change appends one relationship log row naming the actor and the
 *    membership's previous and new role and status, so an owner's team
 *    changes can later be reversed by actor.
 *  - The system ends memberships in three cases, logged with actor
 *    'system': a member's end cancels the open invites they sent
 *    (`inviter_removed`), a DIFFERENT owner ends the page's whole team
 *    (`owner_changed`), and so does the end of its last owner
 *    (`owner_left`; both in ValidatorRelationshipService::endTeam()). All
 *    build their log row with systemEndEvent().
 *  - A page without an owner has no team: nobody but its owner holds a
 *    place, nobody is invited, and no invite is accepted
 *    (`ownership_unresolved`). Leaving, declining and a staff removal
 *    always work.
 *  - A `co_owner` row is never read, written or counted here; owners are
 *    whoever placeOnPage() says owns the page.
 *
 * Every method takes the acting user ids explicitly; nothing reads the
 * current user. Results: ['ok' => true, ...] or
 * ['ok' => false, 'reason' => string, 'status' => int (+ 'retry_after')].
 *
 * @phpstan-import-type TeamMembership from ClaimRepository
 * @phpstan-import-type RecoveryLogRow from Log
 * @phpstan-type RecoveryEvent array{event_id: int, seq: int, action: string, created_at: string, actor_user_id: int, subject_user_id: int, membership_id: int, role: string}
 * @package BCC\Trust\Onchain\Services
 */
final class ValidatorTeamService
{
    /**
     * Invites one page may WRITE per window (accepted or not). Only an invite
     * that passed the decision is charged: the charge is a row in the
     * invite's own transaction, so every refusal (the 429 included) rolls it
     * back, and calls nobody may make can never use up the owner's allowance.
     */
    public const INVITES_PER_PAGE   = 20;
    public const INVITE_WINDOW_SECS = 86400;

    /** Active members plus open invites one page may hold. */
    public const MAX_TEAM_SIZE = 50;

    /** Batches of an ending member's invites cancelled before the change fails closed (far above any live count). */
    private const MAX_CANCEL_ROUNDS = 10;

    /** Why staff remove a member: keys the admin dashboard lists in order. */
    public const STAFF_REMOVE_REASONS = ['added_in_error', 'owner_requested', 'member_requested', 'no_longer_with_validator'];

    public const MAX_STAFF_NOTE = 2000;

    private const RECOVERY_SECONDS = 30 * 86400;

    public const ACTION_ADD    = 'add_team_member';
    public const ACTION_REMOVE = 'remove_team_member';

    /** The password step-up that re-confirms a member (bound to them and their role). */
    public const ACTION_RECONFIRM = 'reconfirm_team_member';

    /** The password step-up that saves the permissions page (bound to target 0, role ''). */
    public const ACTION_CHANGE_PERMISSIONS = 'change_team_permissions';

    /**
     * A member of the page (its owner, or an active administrator or
     * representative) invites $targetId into $role.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int, retry_after?: int}
     */
    public static function inviteByMember(int $actorId, int $pageId, int $targetId, string $role, ?string $stepUpId): array
    {
        if ($actorId <= 0 || $pageId <= 0 || $targetId <= 0 || !PageClaimRolePolicy::isTeamRole($role)) {
            return self::refused('invalid_request', 422);
        }
        if ($targetId === $actorId) {
            return self::refused('invite_not_possible', 409);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }
        $limitKey = 'validator_team_invite:' . $pageId;

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($actorId, $pageId, $targetId, $role, $stepUpId, $limitKey): array {
            $place    = self::actingMember($actorId, $pageId);
            $settings = PageTeamSettings::read($pageId);
            if (!PageClaimRolePolicy::mayInvite($place['role'], $role, $settings, $place['reconfirmed'])) {
                throw new RelationshipRefusal('role_not_allowed', 409);
            }
            // Charged only past the decision, inside this transaction: any
            // later refusal rolls the charge back with the rest.
            if (!RateLimiter::allowByKey($limitKey, self::INVITES_PER_PAGE, self::INVITE_WINDOW_SECS)) {
                throw new RelationshipRefusal('rate_limited', 429);
            }
            $passwordNeeded = $role === PageClaimRolePolicy::ROLE_ADMINISTRATOR || PageClaimRolePolicy::requiresPasswordToInvite($role, $settings);
            $reconfirmed    = self::spendPassword($actorId, $stepUpId, self::ACTION_ADD, $pageId, $targetId, $role, $passwordNeeded);

            return self::writeInvite($pageId, $targetId, $role, $actorId, 'member', $reconfirmed, null, $place['role']);
        }, static fn (array $done): array => self::afterChange('invited', $pageId, $targetId, $actorId, 'member', $done), [$pageId]);

        $out = self::finish($result, $actorId, $pageId, 'invite', $role);
        if (!$out['ok'] && $out['reason'] === 'rate_limited') {
            $out['retry_after'] = max(1, RateLimiter::retryAfterByKey($limitKey, self::INVITES_PER_PAGE, self::INVITE_WINDOW_SECS));
        }

        return $out;
    }

    /**
     * Staff invite $targetId into $role (an invite: the member still
     * accepts). Needs the staff member's password-only step-up, and D3.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function addByStaff(int $staffId, int $pageId, int $targetId, string $role, string $stepUpId, string $note): array
    {
        if ($staffId <= 0 || $pageId <= 0 || $targetId <= 0 || !PageClaimRolePolicy::isTeamRole($role)) {
            return self::refused('invalid_request', 422);
        }
        if (!self::noteIsValid($note)) {
            return self::refused('invalid_note', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($staffId, $pageId, $targetId, $role, $stepUpId, $note): array {
            self::refuseUnlessStaffMayManage($pageId);
            self::requireOwnedPage($pageId);
            self::spendPassword($staffId, $stepUpId, self::ACTION_ADD, $pageId, $targetId, $role, true);

            return self::writeInvite($pageId, $targetId, $role, $staffId, 'staff', true, $note);
        }, static fn (array $done): array => self::afterChange('invited', $pageId, $targetId, $staffId, 'staff', $done), [$pageId]);

        return self::finish($result, $staffId, $pageId, 'staff_add', $role);
    }

    /**
     * The invitee accepts invite $membershipId: from then on they hold the
     * role. They must still be an eligible member and not own the page.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function accept(int $userId, int $membershipId): array
    {
        return self::answerInvite($userId, $membershipId, true);
    }

    /**
     * The invitee declines invite $membershipId (an expired one too).
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function decline(int $userId, int $membershipId): array
    {
        return self::answerInvite($userId, $membershipId, false);
    }

    /**
     * A member of the page removes membership $membershipId (an active
     * member, or a pending invite). Removing an administrator needs the
     * remover's password-only step-up, bound to that member and role.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function removeByMember(int $actorId, int $pageId, int $membershipId, ?string $stepUpId): array
    {
        if ($actorId <= 0 || $pageId <= 0 || $membershipId <= 0) {
            return self::refused('invalid_request', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }
        $memberRole = null;

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($actorId, $pageId, $membershipId, $stepUpId, &$memberRole): array {
            $member     = self::openMembership($membershipId, $pageId);
            $memberRole = $member['role'];
            if ($member['user_id'] === $actorId) {
                throw new RelationshipRefusal('use_leave', 409); // leaving is its own action, never an escalation
            }
            $place = self::actingMember($actorId, $pageId);
            $settings = PageTeamSettings::read($pageId);
            if ($settings === null) {
                throw new RelationshipRefusal('unavailable', 503);
            }
            if (!PageClaimRolePolicy::mayRemove($place['role'], $member['role'], $settings, $place['reconfirmed'])) {
                throw new RelationshipRefusal('role_not_allowed', 409);
            }
            $passwordNeeded = $member['role'] === PageClaimRolePolicy::ROLE_ADMINISTRATOR;
            self::spendPassword($actorId, $stepUpId, self::ACTION_REMOVE, $pageId, $member['user_id'], $member['role'], $passwordNeeded);

            return self::endMembership($member, 'removed', $actorId, 'member', null, $place['role']);
        }, static fn (array $done): array => self::afterChange('removed', $pageId, (int) $done['user_id'], $actorId, 'member', $done), [$pageId]);

        return self::finish($result, $actorId, $pageId, 'remove', $memberRole);
    }

    /**
     * Staff remove membership $membershipId (or cancel a pending invite), for
     * one of STAFF_REMOVE_REASONS. Password-only step-up bound to the
     * member's CURRENT role, read under the lock; D3.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function removeByStaff(int $staffId, int $pageId, int $membershipId, string $reason, string $note, string $stepUpId): array
    {
        if ($staffId <= 0 || $pageId <= 0 || $membershipId <= 0) {
            return self::refused('invalid_request', 422);
        }
        if (!in_array($reason, self::STAFF_REMOVE_REASONS, true)) {
            return self::refused('invalid_reason', 422);
        }
        if (!self::noteIsValid($note)) {
            return self::refused('invalid_note', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($staffId, $pageId, $membershipId, $reason, $note, $stepUpId): array {
            self::refuseUnlessStaffMayManage($pageId);
            $member = self::openMembership($membershipId, $pageId);
            self::spendPassword($staffId, $stepUpId, self::ACTION_REMOVE, $pageId, $member['user_id'], $member['role'], true);

            return self::endMembership($member, $reason, $staffId, 'staff', $note);
        }, static fn (array $done): array => self::afterChange('removed', $pageId, (int) $done['user_id'], $staffId, 'staff', $done), [$pageId]);

        return self::finish($result, $staffId, $pageId, 'staff_remove', null);
    }

    /**
     * An active team member leaves the page's team.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function leave(int $userId, int $pageId): array
    {
        if ($userId <= 0 || $pageId <= 0) {
            return self::refused('invalid_request', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($userId, $pageId): array {
            $member = ClaimRepository::teamMembershipOfUserForUpdate($userId, $pageId);
            if ($member === null || $member['status'] !== ClaimStatus::ACTIVE) {
                throw new RelationshipRefusal('membership_not_found', 404);
            }
            if (!PageClaimRolePolicy::may($member['role'], PageClaimRolePolicy::SELF_LEAVE_TEAM, PageTeamSettings::read($pageId), $member['reconfirmed'])) {
                throw new RelationshipRefusal('role_not_allowed', 409);
            }

            return self::endMembership($member, 'left', $userId, 'member', null);
        }, static fn (array $done): array => self::afterChange('left', $pageId, $userId, $userId, 'member', $done), [$pageId]);

        return self::finish($result, $userId, $pageId, 'leave', null);
    }

    /**
     * An active team member chooses whether the page shows them publicly.
     * Choosing what is already set changes and logs nothing.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function setVisibility(int $userId, int $pageId, bool $showPublicly): array
    {
        if ($userId <= 0 || $pageId <= 0) {
            return self::refused('invalid_request', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($userId, $pageId, $showPublicly): array {
            $member = ClaimRepository::teamMembershipOfUserForUpdate($userId, $pageId);
            if ($member === null || $member['status'] !== ClaimStatus::ACTIVE) {
                throw new RelationshipRefusal('membership_not_found', 404);
            }
            if (!PageClaimRolePolicy::may($member['role'], PageClaimRolePolicy::SELF_SET_VISIBILITY, PageTeamSettings::read($pageId), $member['reconfirmed'])) {
                throw new RelationshipRefusal('role_not_allowed', 409);
            }
            if ($member['show_publicly'] === $showPublicly) {
                return ['membership_id' => $member['membership_id'], 'user_id' => $userId, 'role' => $member['role'], 'changed' => false];
            }
            ClaimRepository::updateTeamMembership($member, ['show_publicly' => $showPublicly ? 1 : 0]);
            $appended = Log::append([
                'action'          => 'team_visibility_changed',
                'page_id'         => $pageId,
                'subject_user_id' => $userId,
                'actor_kind'      => 'member',
                'actor_user_id'   => $userId,
                'payload'         => ['membership_id' => $member['membership_id'], 'role' => $member['role'], 'show_publicly' => $showPublicly],
            ]);

            return ['membership_id' => $member['membership_id'], 'user_id' => $userId, 'role' => $member['role'], 'changed' => true, 'appended' => $appended];
        }, static fn (array $done): array => ['ok' => true, 'membership_id' => (int) $done['membership_id']], [$pageId]);

        return self::finish($result, $userId, $pageId, 'visibility', null);
    }

    /**
     * The owner's permissions page: the effective grid for both team roles,
     * the defaults, the locked powers, and who saved it when. Owner only.
     * Unreadable settings are `unavailable`, never the defaults.
     *
     * @return array{ok: true, roles: array{administrator: array<string, bool>, representative: array<string, bool>}, defaults: array{administrator: array<string, bool>, representative: array<string, bool>}, locked: list<string>, updated_at: string|null, updated_by: int|null}|array{ok: false, reason: string, status: int}
     */
    public static function permissionsView(int $actorId, int $pageId): array
    {
        if ($actorId <= 0 || $pageId <= 0) {
            return self::refused('invalid_request', 422);
        }
        try {
            $place = self::placeOnPage($actorId, $pageId);
            if ($place['role'] !== PageClaimRolePolicy::ROLE_OPERATOR || !ValidatorLinkTargetCheck::eligible($actorId)) {
                return self::refused('forbidden', 403);
            }
            $view = PageTeamSettings::readView($pageId);
        } catch (RepositoryReadFailure) {
            return self::refused('unavailable', 503);
        } catch (RelationshipRefusal $refusal) {
            return self::refused($refusal->reason, $refusal->status);
        }
        if ($view === null) {
            return self::refused('unavailable', 503);
        }

        return [
            'ok'         => true,
            'roles'      => $view['roles'],
            'defaults'   => PageClaimRolePolicy::DEFAULTS,
            'locked'     => PageClaimRolePolicy::LOCKED,
            'updated_at' => $view['updated_at'],
            'updated_by' => $view['updated_by'],
        ];
    }

    /**
     * The owner saves the permissions page: the full grid for both team
     * roles, confirmed with their password. Logged with the grid before and
     * after; NOT revertable. A team member trying it is refused `forbidden`
     * and audited as an escalation; a malformed grid is `invalid_field`
     * naming the field, checked only once the caller is known to be the owner.
     *
     * @return array{ok: true, changed: bool}|array{ok: false, reason: string, status: int, field?: string}
     */
    public static function changePermissions(int $actorId, int $pageId, mixed $grid, ?string $stepUpId): array
    {
        if ($actorId <= 0 || $pageId <= 0) {
            return self::refused('invalid_request', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        try {
            $new = PageClaimRolePolicy::parseGrid($grid);
        } catch (\InvalidArgumentException $e) {
            $new = $e->getMessage(); // the offending field, said only to the owner
        }
        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($actorId, $pageId, $new, $stepUpId): array {
            $actor = self::actingMember($actorId, $pageId);
            if ($actor['role'] !== PageClaimRolePolicy::ROLE_OPERATOR) {
                throw new RelationshipRefusal('forbidden', 403);
            }
            if (is_string($new)) {
                throw new RelationshipRefusal('invalid_field', 422);
            }
            self::spendPassword($actorId, $stepUpId, self::ACTION_CHANGE_PERMISSIONS, $pageId, 0, '', true);
            $stored = PageTeamSettings::read($pageId);
            if ($stored === null) {
                throw new RelationshipRefusal('unavailable', 503);
            }
            $prev = PageClaimRolePolicy::effective($stored);
            if ($prev === $new) {
                return ['changed' => false];
            }
            PageTeamSettings::write($pageId, $new, $actorId, time());
            $appended = Log::append([
                'action'          => 'team_permissions_changed',
                'page_id'         => $pageId,
                'subject_user_id' => $actorId,
                'actor_kind'      => 'member',
                'actor_user_id'   => $actorId,
                'payload'         => ['prev' => $prev, 'new' => $new],
            ]);

            return ['changed' => true, 'appended' => $appended];
        }, static function (array $done) use ($actorId, $pageId): array {
            if ($done['changed'] === true) {
                self::afterChange('permissions_changed', $pageId, $actorId, $actorId, 'member', $done + ['membership_id' => 0, 'role' => '']);
            }

            return ['ok' => true, 'changed' => (bool) $done['changed']];
        }, [$pageId]);

        if (($result['ok'] ?? false) === true) {
            return ['ok' => true, 'changed' => (bool) ($result['changed'] ?? false)];
        }
        $reason = (string) ($result['reason'] ?? 'unavailable');
        if ($reason === 'forbidden') {
            self::auditRefusedEscalation($actorId, $pageId, 'change_permissions', null);
        }
        $out = self::refused($reason, (int) ($result['status'] ?? 503));
        if ($reason === 'invalid_field' && is_string($new)) {
            $out['field'] = $new;
        }

        return $out;
    }

    /**
     * Re-confirm a member with the actor's password, so powers that reach
     * delegators (newly granted to their role after they joined without one)
     * apply to them. Who may re-confirm a member is who may invite into
     * their role (the invite rule, PageClaimRolePolicy::mayInvite()): the
     * owner anyone, and a member allowed by the invite rule a representative
     * whose every power they hold. Never oneself. Unreadable settings are
     * `unavailable`, never read as a refusal of the actor. An already
     * re-confirmed member is a no-op, with no password spent.
     *
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function reconfirm(int $actorId, int $pageId, int $membershipId, ?string $stepUpId): array
    {
        if ($actorId <= 0 || $pageId <= 0 || $membershipId <= 0) {
            return self::refused('invalid_request', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $targetRole = null;
        $result     = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($actorId, $pageId, $membershipId, $stepUpId, &$targetRole): array {
            $actor  = self::actingMember($actorId, $pageId);
            $member = ClaimRepository::teamMembershipForUpdate($membershipId);
            if ($member === null || $member['page_id'] !== $pageId || $member['status'] !== ClaimStatus::ACTIVE) {
                throw new RelationshipRefusal('membership_not_found', 404);
            }
            $targetRole = $member['role'];
            // Read once; unreadable settings are no answer, so they are never
            // judged (and audited) as the actor lacking the power.
            $settings = PageTeamSettings::read($pageId);
            if ($settings === null) {
                throw new RelationshipRefusal('unavailable', 503);
            }
            if ($member['user_id'] === $actorId
                || !PageClaimRolePolicy::mayInvite($actor['role'], $member['role'], $settings, $actor['reconfirmed'])
            ) {
                throw new RelationshipRefusal('role_not_allowed', 409);
            }
            if ($member['reconfirmed']) {
                return ['membership_id' => $membershipId, 'user_id' => $member['user_id'], 'role' => $member['role'], 'changed' => false];
            }
            self::spendPassword($actorId, $stepUpId, self::ACTION_RECONFIRM, $pageId, $member['user_id'], $member['role'], true);
            ClaimRepository::updateTeamMembership($member, ['reconfirmed' => 1]);
            $appended = Log::append([
                'action'          => 'team_member_reconfirmed',
                'page_id'         => $pageId,
                'subject_user_id' => $member['user_id'],
                'actor_kind'      => 'member',
                'actor_user_id'   => $actorId,
                'payload'         => [
                    'membership_id' => $membershipId,
                    'role'          => $member['role'],
                    'prev'          => ['reconfirmed' => false],
                    'new'           => ['reconfirmed' => true],
                ],
            ]);

            return ['membership_id' => $membershipId, 'user_id' => $member['user_id'], 'role' => $member['role'], 'changed' => true, 'appended' => $appended];
        }, static fn (array $done): array => $done['changed'] === true
            ? self::afterChange('reconfirmed', $pageId, (int) $done['user_id'], $actorId, 'member', $done)
            : ['ok' => true, 'membership_id' => (int) $done['membership_id']], [$pageId]);

        return self::finish($result, $actorId, $pageId, 'reconfirm', $targetRole);
    }

    /**
     * Eligible owner recovery items. Decisions and the single bulk read
     * share the same locks as writes, so no per-event query is needed.
     * Raw log payloads and evidence never leave this service.
     *
     * @return array{ok: true, items: list<RecoveryEvent>}|array{ok: false, reason: string, status: int}
     */
    public static function revertable(int $ownerId, int $pageId): array
    {
        if ($ownerId <= 0 || $pageId <= 0) {
            return self::refused('invalid_request', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $items = [];
        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($ownerId, $pageId, &$items): array {
            self::requireRecoveryOwner($ownerId, $pageId);
            $now = time();
            $facts = self::recoveryFacts($pageId, $now);
            $items = [];
            foreach ($facts['events'] as $row) {
                $candidate = self::recoveryCandidate($row, $ownerId, $pageId, $now);
                if ($candidate !== null && self::revertState($candidate, $facts['events'], $facts['members']) === null) {
                    $items[] = $candidate;
                }
            }

            $items = array_reverse($items);

            return ['ok' => true];
        }, static fn (array $done): array => $done, [$pageId]);
        if (($result['ok'] ?? false) !== true) {
            return self::refused((string) ($result['reason'] ?? 'unavailable'), (int) ($result['status'] ?? 503));
        }

        return ['ok' => true, 'items' => $items];
    }

    /**
     * The current owner explicitly reverses one eligible teammate change.
     * Both the proof and membership are reread under the shared locks; the
     * inverse and its one-use event marker commit in the same transaction.
     * A removal becomes a fresh pending invite, never an active grant.
     *
     * @return array{ok: true, event_id: int, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    public static function revert(int $ownerId, int $pageId, int $eventId): array
    {
        if ($ownerId <= 0 || $pageId <= 0 || $eventId <= 0) {
            return self::refused('invalid_request', 422);
        }
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($ownerId, $pageId, $eventId): array {
            self::requireRecoveryOwner($ownerId, $pageId);
            $now = time();
            $facts = self::recoveryFacts($pageId, $now);
            $candidate = null;
            foreach ($facts['events'] as $row) {
                if ((int) $row->id === $eventId) {
                    $candidate = self::recoveryCandidate($row, $ownerId, $pageId, $now);
                    break;
                }
            }
            if ($candidate === null) {
                throw new RelationshipRefusal('not_revertable', 409);
            }
            $member = ClaimRepository::teamMembershipForUpdate($candidate['membership_id']);
            if ($member !== null && $member['page_id'] !== $pageId) {
                throw new RelationshipRefusal('revert_stale', 409);
            }
            $members = $member === null ? [] : [$member['membership_id'] => $member];
            $refusal = self::revertState($candidate, $facts['events'], $members);
            if ($refusal !== null || $member === null) {
                throw new RelationshipRefusal($refusal ?? 'revert_stale', 409);
            }

            if ($candidate['action'] === 'team_member_invited') {
                $done = self::endMembership($member, 'reverted', $ownerId, 'member', null, PageClaimRolePolicy::ROLE_OPERATOR, $eventId);
                $done['event'] = 'removed';
            } else {
                $done = self::writeInvite($pageId, $member['user_id'], $candidate['role'], $ownerId, 'member', false, null, PageClaimRolePolicy::ROLE_OPERATOR, $eventId);
                $done['event'] = 'invited';
            }

            return $done;
        }, static function (array $done) use ($ownerId, $pageId, $eventId): array {
            $out = self::afterChange((string) $done['event'], $pageId, (int) $done['user_id'], $ownerId, 'member', $done);

            return ['ok' => true, 'event_id' => $eventId, 'membership_id' => $out['membership_id']];
        }, [$pageId]);
        $out = self::finish($result, $ownerId, $pageId, 'revert', null);
        if (!$out['ok']) {
            return $out;
        }

        return ['ok' => true, 'event_id' => $eventId, 'membership_id' => $out['membership_id']];
    }

    /** @throws RelationshipRefusal */
    private static function requireRecoveryOwner(int $ownerId, int $pageId): void
    {
        if (self::actingMember($ownerId, $pageId)['role'] !== PageClaimRolePolicy::ROLE_OPERATOR) {
            throw new RelationshipRefusal('forbidden', 403);
        }
    }

    /**
     * @return array{events: list<RecoveryLogRow>, members: array<int, TeamMembership>}
     */
    private static function recoveryFacts(int $pageId, int $now): array
    {
        $events = Log::recoveryWindow($pageId, $now - self::RECOVERY_SECONDS);
        $ids = [];
        foreach ($events as $row) {
            $payload = self::recoveryPayload($row);
            if (isset($payload['membership_id']) && is_int($payload['membership_id']) && $payload['membership_id'] > 0) {
                $ids[$payload['membership_id']] = $payload['membership_id'];
            }
        }
        $members = [];
        foreach (ClaimRepository::teamMembershipsByIdsStrict($pageId, array_values($ids)) as $member) {
            $members[$member['membership_id']] = $member;
        }

        return ['events' => $events, 'members' => $members];
    }

    /**
     * New logs name the actor's role read under the writer's locks. An
     * older ambiguous row cannot prove a non-owner teammate acted and is
     * therefore excluded, without historical guesses or backfills.
     *
     * @param RecoveryLogRow $row
     * @return RecoveryEvent|null
     */
    private static function recoveryCandidate(object $row, int $ownerId, int $pageId, int $now): ?array
    {
        if ((int) $row->page_id !== $pageId || $row->actor_kind !== 'member'
            || $row->actor_user_id === null || (int) $row->actor_user_id <= 0 || (int) $row->actor_user_id === $ownerId
            || $row->subject_user_id === null || (int) $row->subject_user_id <= 0
            || !in_array($row->action, ['team_member_invited', 'team_member_removed'], true)
        ) {
            return null;
        }
        $at = strtotime($row->created_at . ' UTC');
        if ($at === false || $at < $now - self::RECOVERY_SECONDS || $at > $now) {
            return null;
        }
        $payload = self::recoveryPayload($row);
        if (!isset($payload['actor_role']) || !is_string($payload['actor_role']) || !PageClaimRolePolicy::isTeamRole($payload['actor_role'])
            || !isset($payload['membership_id']) || !is_int($payload['membership_id']) || $payload['membership_id'] <= 0
            || ($row->action === 'team_member_removed' && ($payload['reason'] ?? null) !== 'removed')
        ) {
            return null;
        }
        $next = $payload['new'] ?? null;
        $role = is_array($next) ? ($next['role'] ?? null) : null;
        $expectedStatus = $row->action === 'team_member_invited' ? ClaimStatus::INVITED : ClaimStatus::REVOKED;
        if (!is_string($role) || !PageClaimRolePolicy::isTeamRole($role) || !is_array($next) || ($next['status'] ?? null) !== $expectedStatus) {
            return null;
        }
        if ($row->action === 'team_member_removed') {
            $prev = $payload['prev'] ?? null;
            if (!is_array($prev) || ($prev['role'] ?? null) !== $role || !in_array($prev['status'] ?? null, [ClaimStatus::INVITED, ClaimStatus::ACTIVE], true)) {
                return null;
            }
        }

        return [
            'event_id' => (int) $row->id, 'seq' => (int) $row->seq, 'action' => $row->action,
            'created_at' => $row->created_at, 'actor_user_id' => (int) $row->actor_user_id,
            'subject_user_id' => (int) $row->subject_user_id, 'membership_id' => $payload['membership_id'], 'role' => $role,
        ];
    }

    /**
     * One stale/used verdict for both the list and the inverse. Inputs are
     * prefetched; this method never performs a repository query.
     *
     * @param RecoveryEvent $candidate
     * @param list<RecoveryLogRow> $events
     * @param array<int, TeamMembership> $members
     */
    private static function revertState(array $candidate, array $events, array $members): ?string
    {
        foreach ($events as $row) {
            if ((int) $row->seq <= $candidate['seq']) {
                continue;
            }
            $payload = self::recoveryPayload($row);
            if (($payload['reverts_event_id'] ?? null) === $candidate['event_id']) {
                return 'not_revertable';
            }
            if (($payload['membership_id'] ?? null) !== $candidate['membership_id']) {
                continue;
            }
            if ($candidate['action'] !== 'team_member_invited'
                || !in_array($row->action, ['team_invite_accepted', 'team_visibility_changed', 'team_member_reconfirmed'], true)
            ) {
                return 'revert_stale';
            }
        }
        $member = $members[$candidate['membership_id']] ?? null;
        if ($member === null || $member['user_id'] !== $candidate['subject_user_id'] || $member['role'] !== $candidate['role']) {
            return 'revert_stale';
        }
        $expected = $candidate['action'] === 'team_member_invited' ? [ClaimStatus::INVITED, ClaimStatus::ACTIVE] : [ClaimStatus::REVOKED];

        return in_array($member['status'], $expected, true) ? null : 'revert_stale';
    }

    /**
     * @param RecoveryLogRow $row
     * @return array<mixed>
     */
    private static function recoveryPayload(object $row): array
    {
        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new \UnexpectedValueException('Unreadable team recovery event.');
        }

        return $payload;
    }

    /**
     * The viewer's place on the page, read LIVE and fail-closed inside the
     * caller's transaction: 'operator' for the page's verified owner, their
     * ACTIVE team role, or null. A page nobody owns gives nobody a place, and
     * neither does one whose owner rows disagree (AMBIGUOUS). This is the one
     * "who owns this page" seam for team decisions (co-owners join it in A4).
     *
     * @return array{role: string|null, reconfirmed: bool}
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal when the page's ownership is unresolved
     */
    public static function placeOnPage(int $userId, int $pageId): array
    {
        $owner = ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId);
        if ($owner['state'] === ClaimRepository::OPERATOR_AMBIGUOUS) {
            throw new RelationshipRefusal('ownership_unresolved', 409);
        }
        if ($owner['state'] === ClaimRepository::OPERATOR_RESOLVED && $owner['user_id'] === $userId) {
            return ['role' => PageClaimRolePolicy::ROLE_OPERATOR, 'reconfirmed' => true];
        }
        if ($owner['state'] === ClaimRepository::OPERATOR_UNCLAIMED) {
            return ['role' => null, 'reconfirmed' => false];
        }
        $member = ClaimRepository::activeTeamMembershipStrict($userId, $pageId);

        return $member === null
            ? ['role' => null, 'reconfirmed' => false]
            : ['role' => $member['role'], 'reconfirmed' => $member['reconfirmed']];
    }

    /**
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal when nobody owns the page, or its owner rows disagree
     */
    private static function requireOwnedPage(int $pageId): void
    {
        if (ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId)['state'] !== ClaimRepository::OPERATOR_RESOLVED) {
            throw new RelationshipRefusal('ownership_unresolved', 409);
        }
    }

    /**
     * The acting member's place, refusing anyone with none, and anyone whose
     * account is not an eligible member any more (suspended, banned,
     * unvalidated: they keep no team or owner powers).
     *
     * @return array{role: string, reconfirmed: bool}
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    private static function actingMember(int $actorId, int $pageId): array
    {
        $place = self::placeOnPage($actorId, $pageId);
        if ($place['role'] === null || !ValidatorLinkTargetCheck::eligible($actorId)) {
            throw new RelationshipRefusal('forbidden', 403);
        }

        return ['role' => $place['role'], 'reconfirmed' => $place['reconfirmed']];
    }

    /**
     * Spend the actor's password-only step-up when one is given or needed.
     * True when a password was confirmed (the member is then `reconfirmed`).
     *
     * @throws RelationshipRefusal password_required (422) when needed and absent; step_up_invalid (403) when it does not bind
     */
    private static function spendPassword(int $actorId, ?string $stepUpId, string $action, int $pageId, int $memberId, string $role, bool $needed): bool
    {
        if ($stepUpId === null || $stepUpId === '') {
            if ($needed) {
                throw new RelationshipRefusal('password_required', 422);
            }
            return false;
        }
        if (!ValidatorStepUpService::consumeInTransaction($actorId, $stepUpId, $action, $pageId, $memberId, $role)) {
            throw new RelationshipRefusal('step_up_invalid', 403);
        }

        return true;
    }

    /**
     * D3 for team changes: staff may manage the team of a STAFF-approved
     * owner, never of an owner proven by a wallet or key or whose method is
     * unknown. On a page without an owner they may only remove.
     *
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal wallet_owner_present (409)
     */
    private static function refuseUnlessStaffMayManage(int $pageId): void
    {
        if (self::teamLockedForStaff($pageId)) {
            throw new RelationshipRefusal('wallet_owner_present', 409);
        }
    }

    /**
     * Is the page's team locked for staff (D3)? True when any verified owner
     * claim on the page is proven by a wallet or key, or by an unknown
     * method. Read fail-closed (a failed read throws).
     *
     * @throws RepositoryReadFailure
     */
    public static function teamLockedForStaff(int $pageId): bool
    {
        foreach (ClaimRepository::ownerClaimsForPageStrict($pageId) as $claim) {
            if (ValidatorRelationshipService::lockedForStaff($claim['verification_method'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The invite write, its checks on the invitee, and its log row.
     *
     * @return array<string, mixed>
     * @throws RelationshipRefusal
     * @throws RepositoryReadFailure
     */
    private static function writeInvite(int $pageId, int $targetId, string $role, int $actorId, string $actorKind, bool $reconfirmed, ?string $note, ?string $actorRole = null, ?int $revertsEventId = null): array
    {
        self::requireInvitePair($actorId, $targetId);
        if (!ValidatorLinkTargetCheck::eligible($targetId)) {
            throw new RelationshipRefusal('invite_not_possible', 409);
        }
        if (self::placeOnPage($targetId, $pageId)['role'] === PageClaimRolePolicy::ROLE_OPERATOR) {
            throw new RelationshipRefusal('is_owner', 409);
        }
        $now = time();
        // Live rows only, read in SQL: expired invites, however many, never
        // hide a live row from the count (the read's limit is above the cap).
        if (count(ClaimRepository::liveTeamMembershipsForPageStrict($pageId, $now)) >= self::MAX_TEAM_SIZE) {
            throw new RelationshipRefusal('invite_not_possible', 409);
        }

        $byStaff = $actorKind === 'staff';
        $write   = ClaimRepository::inviteTeamMember($targetId, $pageId, $role, $actorId, $byStaff, $reconfirmed, $now);
        if (!$write['ok']) {
            throw new RelationshipRefusal($write['reason'], 409);
        }
        $appended = Log::append([
            'action'          => 'team_member_invited',
            'page_id'         => $pageId,
            'subject_user_id' => $targetId,
            'actor_kind'      => $actorKind,
            'actor_user_id'   => $actorId,
            'payload'         => [
                'membership_id'  => $write['membership_id'],
                'prev'           => $write['prev'],
                'new'            => ['role' => $role, 'status' => ClaimStatus::INVITED],
                'added_by_staff' => $byStaff,
                'step_up'        => $reconfirmed ? 'password' : null,
                'actor_role'     => $actorRole,
                'reverts_event_id' => $revertsEventId,
            ],
            'evidence_note'   => $byStaff && $note !== null && $note !== '' ? $note : null,
        ]);

        return ['membership_id' => $write['membership_id'], 'user_id' => $targetId, 'role' => $role, 'appended' => $appended];
    }

    /** A definite block is a generic refusal; an unreadable pair is retryable. */
    private static function requireInvitePair(int $actorId, int $targetId): void
    {
        $blocked = \BCC\Core\Repositories\PeepSoBlockRepository::isMutuallyBlockedOrUnknown($actorId, $targetId);
        if ($blocked === null) {
            throw new RelationshipRefusal('unavailable', 503);
        }
        if ($blocked) {
            throw new RelationshipRefusal('invite_not_possible', 409);
        }
    }

    /**
     * Acceptance grants the role only while its inviter can still grant
     * that role under the live grid. Losing a power does not cancel the
     * pending row; the inviter can restore authority or the member decline.
     *
     * @param TeamMembership $member
     */
    private static function requireCurrentInviter(array $member, int $pageId): void
    {
        $inviter = $member['invited_by'];
        if ($inviter === null || $inviter <= 0) {
            throw new RelationshipRefusal('invite_not_possible', 409);
        }
        self::requireInvitePair($inviter, $member['user_id']);
        if ($member['added_by_staff']) {
            return;
        }
        $place = self::placeOnPage($inviter, $pageId);
        $settings = PageTeamSettings::read($pageId);
        if ($settings === null) {
            throw new RelationshipRefusal('unavailable', 503);
        }
        if (!ValidatorLinkTargetCheck::eligible($inviter)
            || !PageClaimRolePolicy::mayInvite($place['role'], $member['role'], $settings, $place['reconfirmed'])
        ) {
            throw new RelationshipRefusal('invite_not_possible', 409);
        }
    }

    /**
     * End a membership (revoked) and log it. Any member's end (removed by a
     * member or staff, or leaving) also cancels the OPEN invites they sent
     * on the page (Phillip, 2026-12-02): an invite never outlives its
     * inviter's place on the team. Members who already accepted stay, and
     * staff invites are never theirs to lose.
     *
     * @param TeamMembership $member
     * @return array<string, mixed>
     * @throws RepositoryReadFailure
     */
    private static function endMembership(array $member, string $reason, int $actorId, string $actorKind, ?string $note, ?string $actorRole = null, ?int $revertsEventId = null): array
    {
        ClaimRepository::updateTeamMembership($member, ['status' => ClaimStatus::REVOKED]);
        $appended = Log::append([
            'action'          => 'team_member_removed',
            'page_id'         => $member['page_id'],
            'subject_user_id' => $member['user_id'],
            'actor_kind'      => $actorKind,
            'actor_user_id'   => $actorId,
            'payload'         => [
                'membership_id' => $member['membership_id'],
                'role'          => $member['role'],
                'reason'        => $reason,
                'prev'          => ['role' => $member['role'], 'status' => $member['status']],
                'new'           => ['role' => $member['role'], 'status' => ClaimStatus::REVOKED],
                'actor_role'    => $actorRole,
                'reverts_event_id' => $revertsEventId,
            ],
            'evidence_note'   => $note !== null && $note !== '' ? $note : null,
        ]);

        // Read in SQL by inviter (accepted members, others' and staff invites,
        // and dead invites never match), batch by batch: each cancelled batch
        // leaves the read, so the next one is new. Past the bound the whole
        // change fails closed (503, rolled back), never half-done.
        $cancelled = [];
        $lastAppended = $appended;
        $now       = time();
        for ($round = 0; ; $round++) {
            if ($round >= self::MAX_CANCEL_ROUNDS) {
                throw new \RuntimeException("The ending member's invites did not clear within the bound.");
            }
            $batch = ClaimRepository::liveInvitesSentByStrict($member['page_id'], $member['user_id'], $now);
            foreach ($batch as $invite) {
                ClaimRepository::updateTeamMembership($invite, ['status' => ClaimStatus::REVOKED]);
                $lastAppended = Log::append(self::systemEndEvent($invite, 'inviter_removed', ['inviter_user_id' => $member['user_id']]));
                $cancelled[] = ['membership_id' => $invite['membership_id'], 'user_id' => $invite['user_id'], 'role' => $invite['role']];
            }
            if (count($batch) < ClaimRepository::TEAM_READ_LIMIT) {
                break;
            }
        }

        return ['membership_id' => $member['membership_id'], 'user_id' => $member['user_id'], 'role' => $member['role'], 'appended' => $lastAppended, 'primary_event_id' => $appended['id'], 'lost_place' => $member['status'] === ClaimStatus::ACTIVE, 'cancelled' => $cancelled];
    }

    /**
     * The log event of a membership the SYSTEM ended, as a consequence, not
     * an actor's choice: an inviter's open invites when their membership
     * ends (`inviter_removed`), the old team when the page's owner changes
     * (`owner_changed`) or its last owner is gone (`owner_left`). The caller
     * revokes the row and appends this inside its locked transaction (each
     * append stays in a method the lock-order guard can see is wrapped).
     *
     * @param TeamMembership $member the row as read, before it was revoked
     * @param array<string, int> $context extra payload (who left; who now owns the page)
     * @return array{action: string, page_id: int, subject_user_id: int, actor_kind: string, actor_user_id: null, payload: array<string, mixed>}
     */
    public static function systemEndEvent(array $member, string $reason, array $context): array
    {
        return [
            'action'          => 'team_member_removed',
            'page_id'         => $member['page_id'],
            'subject_user_id' => $member['user_id'],
            'actor_kind'      => 'system',
            'actor_user_id'   => null,
            'payload'         => [
                'membership_id' => $member['membership_id'],
                'role'          => $member['role'],
                'reason'        => $reason,
                'prev'          => ['role' => $member['role'], 'status' => $member['status']],
                'new'           => ['role' => $member['role'], 'status' => ClaimStatus::REVOKED],
            ] + $context,
        ];
    }

    /**
     * After the commit of memberships the system ended: per membership, the
     * audit row and the change hook (actor 0, 'system'). `lost_place` marks
     * the accepted members who lost their place (an invite nobody accepted
     * has none to lose); they are told, each once per log event. Never throws.
     *
     * @param list<array{membership_id: int, user_id: int, role: string, lost_place?: bool, appended?: array{id: int, seq: int, row_hash: string}}> $ended
     */
    public static function announceSystemEnds(int $pageId, array $ended, string $reason): void
    {
        foreach ($ended as $one) {
            try {
                // Actor 0, never null: a null actor falls back to the request's
                // user, which would credit the claimer or remover with it.
                AuditLogger::log('validator_team_removed', $pageId, ['member_user_id' => $one['user_id'], 'membership_id' => $one['membership_id'], 'role' => $one['role'], 'actor_kind' => 'system', 'reason' => $reason], 'page', 0);
            } catch (\Throwable $e) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] validator team audit failed', ['event' => 'removed', 'error' => $e->getMessage()]);
            }
            try {
                do_action('bcc_validator_team_changed', 'removed', $pageId, $one['user_id'], 0, 'system', $one['membership_id'], $one['role'], $one['appended']['id'] ?? 0, $one['lost_place'] ?? false);
            } catch (\Throwable $e) {
                \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'followup_failed');
                \BCC\Core\Log\Logger::warning('[bcc-trust] validator team change listener failed', ['event' => 'removed', 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The membership $membershipId on $pageId, locked, holding something (an
     * invite or an active member; an expired invite can still be removed).
     *
     * @return TeamMembership
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal membership_not_found (404)
     */
    private static function openMembership(int $membershipId, int $pageId): array
    {
        $member = ClaimRepository::teamMembershipForUpdate($membershipId);
        if ($member === null || $member['page_id'] !== $pageId
            || !in_array($member['status'], [ClaimStatus::INVITED, ClaimStatus::ACTIVE], true)
        ) {
            throw new RelationshipRefusal('membership_not_found', 404);
        }

        return $member;
    }

    /**
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    private static function answerInvite(int $userId, int $membershipId, bool $accept): array
    {
        if ($userId <= 0 || $membershipId <= 0) {
            return self::refused('invalid_request', 422);
        }
        try {
            $found = ClaimRepository::teamMembershipStrict($membershipId);
        } catch (RepositoryReadFailure) {
            return self::refused('unavailable', 503);
        }
        if ($found === null || $found['user_id'] !== $userId) {
            return self::refused('membership_not_found', 404);
        }
        $pageId      = $found['page_id'];
        $validatorId = self::validatorFor($pageId);
        if (is_array($validatorId)) {
            return $validatorId;
        }

        $result = ValidatorRelationshipLocks::underLocks($validatorId, static function () use ($userId, $membershipId, $pageId, $accept): array {
            $member = ClaimRepository::teamMembershipForUpdate($membershipId);
            if ($member === null || $member['user_id'] !== $userId || $member['page_id'] !== $pageId) {
                throw new RelationshipRefusal('membership_not_found', 404);
            }
            if ($member['status'] !== ClaimStatus::INVITED) {
                throw new RelationshipRefusal('not_pending', 409);
            }
            $now = time();
            if (!$accept) {
                ClaimRepository::updateTeamMembership($member, ['status' => ClaimStatus::REVOKED]);
                $action = 'team_invite_declined';
                $new    = ClaimStatus::REVOKED;
            } else {
                if (ClaimRepository::teamInviteExpired($member['invite_expires_at'], $now)) {
                    throw new RelationshipRefusal('invite_expired', 409);
                }
                self::requireOwnedPage($pageId);
                if (self::placeOnPage($userId, $pageId)['role'] === PageClaimRolePolicy::ROLE_OPERATOR) {
                    throw new RelationshipRefusal('is_owner', 409);
                }
                if (!ValidatorLinkTargetCheck::eligible($userId)) {
                    throw new RelationshipRefusal('invite_not_possible', 409);
                }
                self::requireCurrentInviter($member, $pageId);
                ClaimRepository::updateTeamMembership($member, ['status' => ClaimStatus::ACTIVE, 'accepted_at' => gmdate('Y-m-d H:i:s', $now)]);
                $action = 'team_invite_accepted';
                $new    = ClaimStatus::ACTIVE;
            }
            $appended = Log::append([
                'action'          => $action,
                'page_id'         => $pageId,
                'subject_user_id' => $userId,
                'actor_kind'      => 'member',
                'actor_user_id'   => $userId,
                'payload'         => [
                    'membership_id' => $membershipId,
                    'role'          => $member['role'],
                    'prev'          => ['role' => $member['role'], 'status' => $member['status']],
                    'new'           => ['role' => $member['role'], 'status' => $new],
                ],
            ]);

            return ['membership_id' => $membershipId, 'user_id' => $userId, 'role' => $member['role'], 'appended' => $appended];
        }, static fn (array $done): array => self::afterChange($accept ? 'accepted' : 'declined', $pageId, $userId, $userId, 'member', $done), [$pageId]);

        return self::finish($result, $userId, $pageId, $accept ? 'accept' : 'decline', null);
    }

    /**
     * After a team change COMMITTED: the audit row and the change hook
     * (the owner's email listens to every event; on 'invited' the invited
     * member's bell and email listen too, and on 'removed' the bell of a
     * member who had accepted). Never fails the change.
     *
     * @param array<string, mixed> $done
     * @return array{ok: true, membership_id: int}
     */
    private static function afterChange(string $event, int $pageId, int $memberId, int $actorId, string $actorKind, array $done): array
    {
        $membershipId = (int) ($done['membership_id'] ?? 0);
        $role         = (string) ($done['role'] ?? '');
        try {
            AuditLogger::log('validator_team_' . $event, $pageId, ['member_user_id' => $memberId, 'membership_id' => $membershipId, 'role' => $role, 'actor_kind' => $actorKind], 'page', $actorId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] validator team audit failed', ['event' => $event, 'error' => $e->getMessage()]);
        }
        try {
            $appended = $done['appended'] ?? null;
            $primaryEventId = $done['primary_event_id'] ?? null;
            $eventId = is_int($primaryEventId) ? $primaryEventId : (is_array($appended) ? (int) ($appended['id'] ?? 0) : 0);
            do_action('bcc_validator_team_changed', $event, $pageId, $memberId, $actorId, $actorKind, $membershipId, $role, $eventId, (bool) ($done['lost_place'] ?? false));
        } catch (\Throwable $e) {
            \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'followup_failed');
            \BCC\Core\Log\Logger::warning('[bcc-trust] validator team change listener failed', ['event' => $event, 'error' => $e->getMessage()]);
        }
        /** @var list<array{membership_id: int, user_id: int, role: string}> $cancelled */
        $cancelled = $done['cancelled'] ?? [];
        self::announceSystemEnds($pageId, $cancelled, 'inviter_removed');

        return ['ok' => true, 'membership_id' => $membershipId];
    }

    /**
     * The lock runner's result as this class returns it. A team member
     * refused an owner's action is audited (an escalation attempt).
     *
     * @param array<string, mixed> $result
     * @return array{ok: true, membership_id: int}|array{ok: false, reason: string, status: int}
     */
    private static function finish(array $result, int $actorId, int $pageId, string $attempt, ?string $targetRole): array
    {
        if (($result['ok'] ?? false) === true) {
            return ['ok' => true, 'membership_id' => (int) ($result['membership_id'] ?? 0)];
        }
        $reason = (string) ($result['reason'] ?? 'unavailable');
        if ($reason === 'role_not_allowed') {
            self::auditRefusedEscalation($actorId, $pageId, $attempt, $targetRole);
        }

        return self::refused($reason, (int) ($result['status'] ?? 503));
    }

    /**
     * Audit a team member's refused attempt at a power they do not hold.
     * Only a team member's attempt is an escalation; the owner is never
     * refused by the policy, and a stranger is refused as `forbidden`.
     */
    private static function auditRefusedEscalation(int $actorId, int $pageId, string $attempt, ?string $targetRole): void
    {
        try {
            $member = ClaimRepository::activeTeamMembershipStrict($actorId, $pageId);
            if ($member === null) {
                return;
            }
            AuditLogger::log('validator_team_escalation_refused', $pageId, ['attempt' => $attempt, 'actor_role' => $member['role'], 'target_role' => $targetRole], 'page', $actorId);
        } catch (\Throwable $e) {
            \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'followup_failed');
            \BCC\Core\Log\Logger::warning('[bcc-trust] validator team escalation audit failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The validator whose claim lock guards $pageId, or the refusal.
     *
     * @return int|array{ok: false, reason: string, status: int}
     */
    private static function validatorFor(int $pageId): int|array
    {
        try {
            $validator = ValidatorRepository::findFirstByPageIdStrict($pageId);
        } catch (RepositoryReadFailure) {
            return self::refused('unavailable', 503);
        }
        if ($validator === null) {
            return self::refused('not_a_validator_page', 404);
        }

        return (int) $validator->validator_id;
    }

    /** A staff note is optional plain text: valid UTF-8, bounded. */
    private static function noteIsValid(string $note): bool
    {
        return mb_check_encoding($note, 'UTF-8') && mb_strlen($note) <= self::MAX_STAFF_NOTE;
    }

    /** @return array{ok: false, reason: string, status: int} */
    private static function refused(string $reason, int $status): array
    {
        return ['ok' => false, 'reason' => $reason, 'status' => $status];
    }
}
