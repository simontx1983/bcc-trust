<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Core\Support\Permission;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\PublicIdentity;
use BCC\Trust\Onchain\Repositories\AdminValidatorRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorTeamReadRepository as Reads;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy as Policy;
use BCC\Trust\Onchain\Services\PageTeamSettings;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use BCC\Trust\Onchain\Services\ValidatorLinkTargetCheck;
use BCC\Trust\Onchain\Services\ValidatorTeamService as Teams;

/**
 * Private member-team projections. No stored relationship payload reaches a DTO.
 * Authority is read live; only public identity labels are batch-primed.
 *
 * @phpstan-import-type TeamMembership from ClaimRepository
 * @phpstan-import-type PageRef from Reads
 * @phpstan-import-type Entry from Permission
 * @phpstan-type UserRef array{user_id:int,handle:string,display_name:string,avatar_url:string|null}
 * @phpstan-type Membership array{membership_id:int,user:UserRef,role:string,status:string,added_by:UserRef|null,added_by_staff:bool,invited_at:string,expires_at:string|null,accepted_at:string|null,show_publicly:bool,needs_reconfirm:bool}
 * @phpstan-type Revertable array{event_id:int,kind:string,actor:UserRef|null,at:string,summary:string}
 * @phpstan-type Recovery array{status:'available',items:list<Revertable>}|array{status:'unavailable',items:null}|array{status:'not_applicable',items:null}
 * @phpstan-type Can array<string,bool|Entry|array{administrator:Entry,representative:Entry}>
 * @phpstan-type TeamView array{page:PageRef,viewer:array{role:string,membership_id:int|null,show_publicly:bool|null},can:Can,requires_password_to_invite:array{administrator:bool,representative:bool},items:list<Membership>,recovery:Recovery}
 * @phpstan-type PermissionsView array{page:PageRef,powers:list<array{key:string,label:string,description:string}>,roles:array{administrator:array<string,bool>,representative:array<string,bool>},defaults:array{administrator:array<string,bool>,representative:array<string,bool>},locked:list<array{key:string,label:string,reason:string}>,updated_at:string|null,updated_by:UserRef|null,can:array{edit_permissions:Entry}}
 * @phpstan-type Pagination array{next_cursor:string|null,has_more:bool}
 * @phpstan-type MyInvite array{membership_id:int,page:PageRef,role:string,invited_by:UserRef|null,added_by_staff:bool,invited_at:string,expires_at:string}
 * @phpstan-type MyTeam array{membership_id:int,page:PageRef,role:string}
 */
final class ValidatorTeamReadService
{
    /** @var array<string,array{string,string}> */
    private const POWER_COPY = [
        Policy::POWER_PUBLISH_ANNOUNCEMENTS => ['Publish announcements', 'Publish announcements for this validator.'],
        Policy::POWER_REPLY_REVIEWS => ['Reply to reviews', 'Reply to reviews for this validator.'],
        Policy::POWER_REPLY_MESSAGES => ['Reply to messages', 'Read and reply to operator messages.'],
        Policy::POWER_POST_FEED => ['Post to the feed', 'Publish feed posts for this validator.'],
        Policy::POWER_EDIT_PROFILE => ['Edit profile', 'Edit this validator’s profile details.'],
        Policy::POWER_EDIT_LINKS => ['Edit links', 'Edit this validator’s links.'],
        Policy::POWER_EDIT_COMMUNITY => ['Edit community', 'Edit this validator’s community settings.'],
        Policy::POWER_EDIT_NOTIFICATIONS => ['Edit notifications', 'Edit this validator’s notification settings.'],
        Policy::POWER_MANAGE_REPRESENTATIVES => ['Manage representatives', 'Invite or remove representatives within your permissions.'],
        Policy::POWER_MESSAGE_HISTORY_BEFORE_JOIN => ['Read earlier messages', 'Read operator messages from before joining the team.'],
        Policy::POWER_LINKS_UNRESTRICTED => ['Use unrestricted links', 'Use links beyond the restricted link types.'],
    ];

    /** @var array<string,string> */
    private const LOCKED_COPY = [
        Policy::LOCKED_MANAGE_ADMINISTRATORS => 'Manage administrators',
        Policy::LOCKED_TRANSFER_OWNERSHIP => 'Transfer ownership',
        Policy::LOCKED_REMOVE_VALIDATOR_LINK => 'Remove validator link',
        Policy::LOCKED_CHANGE_PERMISSIONS => 'Change team permissions',
    ];

    /**
     * Page privacy applies before management authority, including writes.
     * @return PageRef
     */
    public static function page(int $viewerId, int $pageId): array
    {
        if (!PageAccess::viewerMaySeeId($pageId, $viewerId)) {
            throw new RelationshipRefusal('not_a_validator_page', 404);
        }
        $pages = Reads::pages([$pageId]);
        if (!isset($pages[$pageId])) {
            throw new RelationshipRefusal('not_a_validator_page', 404);
        }
        return $pages[$pageId];
    }

    /** Live member preflight; the writer rechecks action policy under its locks. */
    public static function authorizeMember(int $viewerId, int $pageId): void
    {
        self::place($viewerId, $pageId);
    }

    /**
     * Leaving needs only the viewer's own active membership. It gives no
     * power, so it does not ask who owns the page: also on a page nobody
     * owns, where no team row holds a place, a member can go.
     */
    public static function authorizeLeaving(int $viewerId, int $pageId): void
    {
        if (ClaimRepository::activeTeamMembershipStrict($viewerId, $pageId) === null) {
            self::place($viewerId, $pageId);
            return;
        }
        if (!ValidatorLinkTargetCheck::eligible($viewerId)) {
            throw new RelationshipRefusal('forbidden', 403);
        }
    }

    /** @return TeamView */
    public static function team(int $viewerId, int $pageId): array
    {
        $page = self::page($viewerId, $pageId);
        $place = self::place($viewerId, $pageId);
        $role = $place['role'];
        $settings = self::settings($pageId);
        $members = ClaimRepository::liveTeamMembershipsForPageStrict($pageId, time());
        if (count($members) >= ClaimRepository::TEAM_READ_LIMIT) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'team_read_saturated');
        }
        if ($role === Policy::ROLE_REPRESENTATIVE) {
            $members = array_values(array_filter($members, static fn (array $member): bool => $member['status'] === 'active'));
        }
        $ownMembership = null;
        foreach ($members as $member) {
            if ($member['user_id'] === $viewerId && $member['status'] === 'active') {
                $ownMembership = $member;
            }
        }
        $owner = Policy::isOwnerRole($role);
        if (!$owner && $ownMembership === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'viewer_membership_changed');
        }
        $viewer = ['role' => 'owner', 'membership_id' => null, 'show_publicly' => null];
        if (!$owner && $ownMembership !== null) {
            $viewer = ['role' => $role, 'membership_id' => $ownMembership['membership_id'], 'show_publicly' => $ownMembership['show_publicly']];
        }
        $events = [];
        $recoveryUnavailable = false;
        if ($owner) {
            $result = Teams::revertable($viewerId, $pageId);
            if (!$result['ok']) {
                if ($result['status'] !== 503 || !in_array($result['reason'], ['unavailable', 'busy'], true)) {
                    throw new RelationshipRefusal($result['reason'], $result['status']);
                }
                // Recovery is optional. Prove authority again before isolating
                // its unavailable result: a lost owner role is never hidden.
                $current = self::place($viewerId, $pageId);
                if (!Policy::isOwnerRole($current['role'])) {
                    throw new RelationshipRefusal('forbidden', 403);
                }
                $recoveryUnavailable = true;
            } else {
                $events = $result['items'];
            }
        }
        $ids = [];
        foreach ($members as $member) {
            $ids[] = $member['user_id'];
            if (!$member['added_by_staff'] && $member['invited_by'] !== null) {
                $ids[] = $member['invited_by'];
            }
        }
        foreach ($events as $event) {
            $ids[] = $event['actor_user_id'];
        }
        $users = self::users($ids, $viewerId);
        $items = array_map(static fn (array $member): array => self::membershipDto($member, $settings, $users), $members);
        $recoveryItems = [];
        foreach ($events as $event) {
            $added = $event['action'] === 'team_member_invited';
            $label = $event['role'] === Policy::ROLE_ADMINISTRATOR ? 'administrator' : 'representative';
            $recoveryItems[] = [
                'event_id' => $event['event_id'],
                'kind' => $added ? 'team_member_added' : 'team_member_removed',
                'actor' => $users[$event['actor_user_id']] ?? null,
                'at' => self::iso($event['created_at']),
                'summary' => $added ? 'Invited a ' . $label . '.' : 'Removed a ' . $label . '.',
            ];
        }
        $recovery = ['status' => 'not_applicable', 'items' => null];
        if ($owner) {
            $recovery = $recoveryUnavailable
                ? ['status' => 'unavailable', 'items' => null]
                : ['status' => 'available', 'items' => $recoveryItems];
        }
        return [
            'page' => $page,
            'viewer' => $viewer,
            'can' => self::capabilities($role, $settings, $place['reconfirmed']),
            'requires_password_to_invite' => ['administrator' => true,
                'representative' => Policy::requiresPasswordToInvite(Policy::ROLE_REPRESENTATIVE, $settings)],
            'items' => $items, 'recovery' => $recovery,
        ];
    }

    /** @return PermissionsView */
    public static function permissions(int $viewerId, int $pageId): array
    {
        $page = self::page($viewerId, $pageId);
        $result = Teams::permissionsView($viewerId, $pageId);
        if (!$result['ok']) {
            throw new RelationshipRefusal($result['reason'], $result['status']);
        }
        $users = self::users($result['updated_by'] === null ? [] : [$result['updated_by']], $viewerId);
        $powers = [];
        foreach (Policy::DELEGABLE as $power) {
            [$label, $description] = self::POWER_COPY[$power];
            $powers[] = ['key' => $power, 'label' => $label, 'description' => $description];
        }
        $locked = [];
        foreach ($result['locked'] as $key) {
            $locked[] = ['key' => $key, 'label' => self::LOCKED_COPY[$key], 'reason' => 'Only the owner can use this permission.'];
        }
        return ['page' => $page, 'powers' => $powers, 'roles' => $result['roles'], 'defaults' => $result['defaults'],
            'locked' => $locked, 'updated_at' => self::nullableIso($result['updated_at']),
            'updated_by' => $result['updated_by'] === null ? null : ($users[$result['updated_by']] ?? null),
            'can' => ['edit_permissions' => Permission::allow()]];
    }

    /**
     * An exact canonical row for credential binding; the writer checks it again under lock.
     * @return TeamMembership
     */
    public static function binding(int $pageId, int $membershipId): array
    {
        $member = ClaimRepository::teamMembershipStrict($membershipId);
        if ($member === null || $member['page_id'] !== $pageId) {
            throw new RelationshipRefusal('membership_not_found', 404);
        }
        return $member;
    }

    /**
     * Action scope precedes target lookup and credential binding. This is a
     * transport preflight; the writer rechecks the same policy under lock.
     * @return TeamMembership
     */
    public static function bindingForAction(int $viewerId, int $pageId, int $membershipId, string $action): array
    {
        $place = self::place($viewerId, $pageId);
        $settings = self::settings($pageId);
        $mayTarget = static fn (string $role): bool => match ($action) {
            Teams::ACTION_REMOVE => Policy::mayRemove($place['role'], $role, $settings, $place['reconfirmed']),
            Teams::ACTION_RECONFIRM => Policy::mayInvite($place['role'], $role, $settings, $place['reconfirmed']),
            default => throw new \InvalidArgumentException('Unknown team target action.'),
        };
        $mayManage = false;
        foreach (Policy::TEAM_ROLES as $role) {
            if ($mayTarget($role)) {
                $mayManage = true;
                break;
            }
        }
        if (!$mayManage) {
            throw new RelationshipRefusal('role_not_allowed', 409);
        }
        $member = self::binding($pageId, $membershipId);
        if (!$mayTarget($member['role'])) {
            throw new RelationshipRefusal('membership_not_found', 404);
        }
        return $member;
    }

    /**
     * Refreshed write result; never used to authorize the preceding write.
     * @return Membership
     */
    public static function membership(int $viewerId, int $pageId, int $membershipId): array
    {
        self::page($viewerId, $pageId);
        self::place($viewerId, $pageId);
        $member = self::binding($pageId, $membershipId);
        if (!in_array($member['status'], ['invited', 'active'], true)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'membership_result_changed');
        }
        $ids = [$member['user_id']];
        if (!$member['added_by_staff'] && $member['invited_by'] !== null) {
            $ids[] = $member['invited_by'];
        }
        return self::membershipDto($member, self::settings($pageId), self::users($ids, $viewerId));
    }

    /** @return array{items:list<MyInvite>,pagination:Pagination} */
    public static function invites(int $viewerId, int $before, int $limit): array
    {
        $rows = Reads::pendingInvites($viewerId, $before, $limit, time());
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $pages = self::visiblePages(array_column($rows, 'page_id'), $viewerId);
        $ids = [];
        foreach ($rows as $row) {
            if (isset($pages[$row['page_id']]) && !$row['added_by_staff'] && $row['invited_by'] !== null) {
                $ids[] = $row['invited_by'];
            }
        }
        $users = self::users($ids, $viewerId);
        $items = [];
        foreach ($rows as $row) {
            if (!isset($pages[$row['page_id']])) {
                continue;
            }
            $items[] = ['membership_id' => $row['membership_id'], 'page' => $pages[$row['page_id']], 'role' => $row['role'],
                'invited_by' => $row['added_by_staff'] || $row['invited_by'] === null ? null : ($users[$row['invited_by']] ?? null),
                'added_by_staff' => $row['added_by_staff'], 'invited_at' => self::iso($row['invited_at']),
                'expires_at' => self::iso($row['expires_at'])];
        }
        $last = $rows === [] ? null : $rows[count($rows) - 1];
        return ['items' => $items, 'pagination' => ['next_cursor' => $hasMore && $last !== null ? (string) $last['membership_id'] : null, 'has_more' => $hasMore]];
    }

    /** @return array{items:list<MyTeam>,pagination:Pagination} */
    public static function activeTeams(int $viewerId, int $before, int $limit): array
    {
        $rows = Reads::activeTeams($viewerId, $before, $limit);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $pages = self::visiblePages(array_column($rows, 'page_id'), $viewerId);
        $items = [];
        foreach ($rows as $row) {
            if (isset($pages[$row['page_id']])) {
                $items[] = ['membership_id' => $row['membership_id'], 'page' => $pages[$row['page_id']], 'role' => $row['role']];
            }
        }
        $last = $rows === [] ? null : $rows[count($rows) - 1];
        return ['items' => $items, 'pagination' => ['next_cursor' => $hasMore && $last !== null ? (string) $last['membership_id'] : null, 'has_more' => $hasMore]];
    }

    /** @return array<mixed> */
    private static function settings(int $pageId): array
    {
        $settings = PageTeamSettings::read($pageId);
        if ($settings === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'team_settings_unavailable');
        }
        return $settings;
    }

    /** @return array{role:string,reconfirmed:bool} */
    private static function place(int $viewerId, int $pageId): array
    {
        $place = Teams::placeOnPage($viewerId, $pageId);
        $role = $place['role'];
        if ($role === null || (!Policy::isOwnerRole($role) && !Policy::isTeamRole($role)) || !ValidatorLinkTargetCheck::eligible($viewerId)) {
            throw new RelationshipRefusal('forbidden', 403);
        }
        return ['role' => $role, 'reconfirmed' => $place['reconfirmed']];
    }

    /**
     * @param list<int> $ids
     * @return array<int,PageRef>
     */
    private static function visiblePages(array $ids, int $viewerId): array
    {
        return Reads::pages(PageAccess::visibleAmong($ids, $viewerId));
    }

    /**
     * @param list<int> $ids
     * @return array<int,UserRef>
     */
    private static function users(array $ids, int $viewerId): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = AdminValidatorRepository::users($ids);
        PrivacySettings::prime($ids);
        cache_users($ids);
        update_meta_cache('user', $ids);
        $out = [];
        foreach ($rows as $id => $row) {
            $handle = PublicIdentity::handle($id, $row['handle'] ?? null);
            $avatar = get_avatar_url($id);
            $out[$id] = ['user_id' => $id, 'handle' => $handle,
                'display_name' => PublicIdentity::visibleName($id, $row['display_name'] ?? null, $row['user_login'] ?? null, $handle, $viewerId),
                'avatar_url' => is_string($avatar) && $avatar !== '' ? $avatar : null];
        }
        return $out;
    }

    /**
     * @param TeamMembership $member
     * @param array<mixed> $settings
     * @param array<int,UserRef> $users
     * @return Membership
     */
    private static function membershipDto(array $member, array $settings, array $users): array
    {
        $user = $users[$member['user_id']] ?? null;
        if ($user === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'required_account_missing');
        }
        return ['membership_id' => $member['membership_id'], 'user' => $user, 'role' => $member['role'],
            'status' => $member['status'] === 'invited' ? 'pending' : 'active',
            'added_by' => $member['added_by_staff'] || $member['invited_by'] === null ? null : ($users[$member['invited_by']] ?? null),
            'added_by_staff' => $member['added_by_staff'], 'invited_at' => self::iso($member['created_at']),
            'expires_at' => self::nullableIso($member['invite_expires_at']), 'accepted_at' => self::nullableIso($member['accepted_at']),
            'show_publicly' => $member['show_publicly'],
            'needs_reconfirm' => Policy::needsReconfirm($member['role'], $member['reconfirmed'], $settings)];
    }

    /**
     * @param array<mixed> $settings
     * @return Can
     */
    private static function capabilities(string $role, array $settings, bool $reconfirmed): array
    {
        $raw = Policy::capabilities($role, $settings, $reconfirmed);
        $can = [];
        foreach (Policy::DELEGABLE as $power) {
            $can[$power] = self::capability($raw[$power] ?? null);
        }
        $can['invite_administrator'] = self::permission(self::capability($raw['invite_administrator'] ?? null));
        $can['invite_representative'] = self::permission(self::capability($raw['invite_representative'] ?? null));
        $remove = $raw['remove'] ?? null;
        if (!is_array($remove)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'team_capability_unavailable');
        }
        $can['remove'] = ['administrator' => self::permission(self::capability($remove['administrator'] ?? null)),
            'representative' => self::permission(self::capability($remove['representative'] ?? null))];
        $can['leave'] = self::permission(self::capability($raw['leave'] ?? null));
        $can['set_visibility'] = self::permission(self::capability($raw['set_visibility'] ?? null));
        return $can;
    }

    private static function capability(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'team_capability_unavailable');
        }
        return $value;
    }

    /** @return Entry */
    private static function permission(bool $allowed): array
    {
        return $allowed ? Permission::allow() : Permission::deny('role_not_allowed');
    }

    private static function nullableIso(?string $date): ?string
    {
        return $date === null ? null : self::iso($date);
    }

    private static function iso(string $date): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $date) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'invalid_team_date');
        }
        return $parsed->format('Y-m-d\TH:i:s\Z');
    }
}
