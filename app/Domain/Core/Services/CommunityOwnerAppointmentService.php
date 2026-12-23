<?php
/**
 * CommunityOwnerAppointmentService — a community without an owner gets one.
 *
 * "Without an owner" is bcc-core's rule (PeepSoGroupRepository::
 * ownerlessGroupIds()): the account PeepSo's owner pointer names does not
 * exist. Site administrators only; AdminCommunityOwnersEndpoint gates every
 * call. This class holds the rules, PeepSoGroupWriter::appointOwner() the
 * write.
 *
 * Who may be appointed:
 *   - a member-made community: an active member who is not read-only and
 *     passes can('receive_community'), the same checks (limit and 30-day wait
 *     included) as the receiver of a transfer. No exception for staff;
 *   - a Hall: an administrator who is an active member of the Hall;
 *   - holder, delegator and official communities: nobody here. They are
 *     listed, and that is all.
 *
 * SECRET COMMUNITIES — OWNER RULING (2026-12-22): administrators see a secret
 * community in this list, by name and marked secret, only while it has no
 * owner, and can appoint a member. Its address is not sent (`slug` and
 * `links.self` are null, also when the privacy can't be read), and its posts
 * and member list stay closed to them. Once it has an owner it is hidden
 * again: both routes then answer exactly as for a community that does not
 * exist (hidden()).
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoGroupWriter;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\AdminPasswordCheck;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Member array{user_id: int, handle: string, display_name: string, avatar_url: string|null}
 * @phpstan-type OwnerlessCommunity array{
 *   id: int,
 *   slug: string|null,
 *   name: string,
 *   kind: string|null,
 *   privacy: string|null,
 *   member_count: int,
 *   can_appoint: array{allowed: bool, reason_code: 'kind_not_supported'|'kind_unknown'|'several_owners'|null},
 *   unfinished_for: Member|null,
 *   links: array{self: string|null}
 * }
 * @phpstan-type AppointmentError array{error: string, message: string, data?: array<string, int|string>}
 * @phpstan-type Appointment array{group_id: int, owner: Member|null, audit_degraded: bool}
 */
final class CommunityOwnerAppointmentService
{
    /** Audit actions. Each fits VARCHAR(50). */
    public const AUDIT_APPOINTED = 'admin_community_owner_appointed';
    /** The writer began, and could not say that the member is the owner now. Part of it may be written. */
    public const AUDIT_UNCONFIRMED = 'admin_community_owner_unconfirmed';

    /** Most rows of one page: bcc-core reads 100 ids at once, and one more than the page is asked for. */
    public const MAX_PAGE_SIZE = 50;

    /**
     * Published communities without an owner, by number, after $afterId.
     *
     * Five bounded reads for the whole page. A read that failed answers 503,
     * never a shorter list. A community whose kind can't be read is listed
     * without kind and privacy, and can't be given an owner until it can.
     *
     * @return array{items: list<OwnerlessCommunity>, pagination: array{has_more: bool, next_cursor: int|null}}|AppointmentError
     */
    public function withoutOwner(int $afterId, int $pageSize): array
    {
        $pageSize   = max(1, min(self::MAX_PAGE_SIZE, $pageSize));
        $unreadable = self::unavailable("The communities couldn't be read just now.");

        $ids = PeepSoGroupRepository::ownerlessGroupIds(max(0, $afterId), $pageSize + 1);
        if ($ids === null) {
            return $unreadable;
        }
        $hasMore = count($ids) > $pageSize;
        $ids     = array_slice($ids, 0, $pageSize);
        $owners  = PeepSoGroupRepository::ownersOrUnknown($ids);
        if ($owners === null) {
            return $unreadable;
        }
        try {
            $started = AdminValidatorReadService::users(array_merge(...array_values(array_column($owners, 'living_rows'))));
        } catch (RepositoryReadFailure) {
            return $unreadable;
        }
        $rows     = PeepSoGroupRepository::findManyByIds($ids);
        $contexts = Plugin::instance()->groupContextResolver()->forManyGroups($ids);

        $items = [];
        foreach ($ids as $id) {
            if (!isset($owners[$id]) || $owners[$id]['owner_id'] !== null) {
                continue; // deleted or appointed between the two reads
            }
            $row = $rows[$id] ?? null;
            if ($row === null) {
                return $unreadable;
            }
            $context = $contexts[$id] ?? null;
            $slug    = self::hidden($context) ? null : (string) $row->post_name;
            $living  = $owners[$id]['living_rows'];
            $reason  = match (true) {
                $context === null             => 'kind_unknown',
                !self::takesAnOwner($context) => 'kind_not_supported',
                count($living) > 1            => 'several_owners',
                default                       => null,
            };
            $items[] = [
                'id'             => $id,
                'slug'           => $slug,
                'name'           => (string) $row->post_title,
                'kind'           => $context?->type->value,
                'privacy'        => $context?->privacy->value,
                'member_count'   => (int) $row->member_count,
                'can_appoint'    => ['allowed' => $reason === null, 'reason_code' => $reason],
                // An appointment that stopped halfway: only this member can finish it.
                'unfinished_for' => count($living) === 1 ? ($started[$living[0]] ?? null) : null,
                'links'          => ['self' => $slug === null ? null : CardUrlMap::groupUrl((string) $context?->type->value, $slug)],
            ];
        }

        return [
            'items'      => $items,
            'pagination' => ['has_more' => $hasMore, 'next_cursor' => $hasMore ? $ids[$pageSize - 1] : null],
        ];
    }

    /**
     * Make $userId the owner of a community that has none.
     *
     * Checked in this order, each a refusal of its own:
     *   1. a published community (404) that can be read (503);
     *   2. it has no owner: 409 `has_owner`, or `other_member_started` /
     *      `several_owners` when an owner row of someone else is left;
     *      $userId already being the owner is 200 with nothing written. A
     *      secret community that has an owner is a 404 in every one of these;
     *   3. its kind takes an owner here: 400 `kind_not_supported`;
     *   4. the administrator's current password: 403 / 429;
     *   5. under the custody locks (community, then member, as a transfer
     *      takes them): 2 again, then who may be appointed (class docblock).
     *
     * @param \WP_REST_Request<array<string, mixed>> $request carries `current_password`
     * @return Appointment|AppointmentError
     */
    public function appoint(int $groupId, int $userId, \WP_REST_Request $request, int $adminId): array
    {
        $published = $groupId > 0 ? PeepSoGroupRepository::findPublishedIdentitiesOrUnknown([$groupId]) : [];
        if ($published === null) {
            return self::unavailable("This community couldn't be read just now. Nothing was changed.");
        }
        if ($published === []) {
            return self::notFound();
        }
        $context = Plugin::instance()->groupContextResolver()->forGroup($groupId);
        $state   = self::ownerState($groupId, $userId, $context);
        if (is_array($state)) {
            return $state;
        }
        if ($context === null) {
            return self::unavailable("This community couldn't be read just now. Nothing was changed.");
        }
        if (!self::takesAnOwner($context)) {
            return self::error('bcc_invalid_request', "This kind of community can't be given an owner here.", 'kind_not_supported');
        }
        if ($state === 'complete') {
            return self::appointment($groupId, $userId, false);
        }

        $refused = AdminPasswordCheck::refusal($request, $adminId, 'community_owner_password', 'Confirm with your current password to appoint an owner.');
        if ($refused !== null) {
            return $refused;
        }

        return self::locked(
            CommunityCustodyService::custodyGroupLockKey($groupId),
            static fn (): array => self::locked(
                CommunityCustodyService::custodyLockKey($userId),
                static fn (): array => self::appointLocked($context, $userId, $adminId)
            )
        );
    }

    /** @return Appointment|AppointmentError */
    private static function appointLocked(GroupContext $context, int $userId, int $adminId): array
    {
        $groupId = $context->groupId;
        $state   = self::ownerState($groupId, $userId, $context);
        if (is_array($state)) {
            return $state;
        }
        if ($state === 'complete') {
            return self::appointment($groupId, $userId, false);
        }
        $refused = self::memberRefusal($context, $userId, $adminId, $state === 'started');
        if ($refused !== null) {
            return $refused;
        }

        ['outcome' => $outcome, 'removed' => $removed] = PeepSoGroupWriter::appointOwner($groupId, $userId);
        // The writer also answers "unavailable" when only its confirming read
        // failed. If the owner is there after all, this call records it: the
        // next one would see a complete appointment and record nothing.
        if ($outcome === PeepSoGroupWriter::OUTCOME_UNAVAILABLE && self::isOwner($groupId, $userId)) {
            $outcome = PeepSoGroupWriter::OUTCOME_DONE;
        }
        if ($outcome === PeepSoGroupWriter::OUTCOME_DONE) {
            if ($context->type === GroupType::User) {
                self::startWait($userId, $groupId);
            }

            $audited = self::audit(self::AUDIT_APPOINTED, $groupId, $userId, $removed, $adminId);
            Plugin::instance()->notificationDispatcher()->onCommunityOwnerAppointed($userId, $groupId);

            return self::appointment($groupId, $userId, !$audited);
        }
        if ($outcome === PeepSoGroupWriter::OUTCOME_REFUSED) {
            return self::ineligible($groupId, $userId, $adminId, 'refused_by_writer');
        }

        // A role changed in this community at the same moment, or a step
        // failed. What is written now is not certain, so say that, and record
        // the attempt with whatever was removed.
        self::audit(self::AUDIT_UNCONFIRMED, $groupId, $userId, $removed, $adminId);

        return $outcome === PeepSoGroupWriter::OUTCOME_CONFLICT
            ? self::error('bcc_conflict', 'This community changed at the same moment. Reload the list. If the community is still there, try again.', 'unconfirmed')
            : ['error' => 'bcc_unavailable', 'message' => "We couldn't confirm the new owner. Reload the list. If the community is still there, try again.", 'data' => ['reason' => 'unconfirmed']];
    }

    /**
     * Whether this member may be appointed. Runs under the custody locks, so
     * the limit it reads is the limit it acts on.
     *
     * `$started`: the member already has the owner row, because an earlier
     * appointment stopped halfway. It passed these checks then, and the row
     * now counts towards the member's own limit, so receive_community is not
     * asked again. The writer still checks suspension.
     *
     * @return AppointmentError|null
     */
    private static function memberRefusal(GroupContext $context, int $userId, int $adminId, bool $started): ?array
    {
        $status = PeepSoGroupRepository::getMembershipStatusOrFail($userId, $context->groupId);
        if ($status === false) {
            return self::unavailable("The member couldn't be checked just now. Nothing was changed.");
        }
        if ($status === null || !str_starts_with($status, 'member') || get_userdata($userId) === false) {
            self::logRefusal($context->groupId, $userId, $adminId, 'not_a_member');

            return self::error('bcc_invalid_request', 'The new owner must already be a member of this community.', 'not_a_member');
        }
        if ($status === 'member_readonly') {
            return self::ineligible($context->groupId, $userId, $adminId, 'member_readonly');
        }
        if ($context->type === GroupType::Hall) {
            return user_can($userId, BearerAuth::ADMIN_CAPABILITY)
                ? null
                : self::error('bcc_invalid_request', 'Only an administrator can own a Hall.', 'not_administrator');
        }
        if ($started) {
            return null;
        }

        $decision = Plugin::instance()->capabilityResolver()->can($userId, 'receive_community');
        if ($decision->isAllowed()) {
            return null;
        }

        // `unavailable` is a read that failed, not something about the member.
        return $decision->reason === 'unavailable'
            ? self::unavailable("The member couldn't be checked just now. Nothing was changed.")
            : self::ineligible($context->groupId, $userId, $adminId, $decision->reason);
    }

    /**
     * Where the community stands, for this member.
     *
     *   free      no owner, on either of PeepSo's books
     *   started   no owner yet, but this member has the owner row
     *   complete  this member is the owner on both books
     *
     * @return 'free'|'started'|'complete'|AppointmentError
     */
    private static function ownerState(int $groupId, int $userId, ?GroupContext $context): string|array
    {
        $owners = PeepSoGroupRepository::ownersOrUnknown([$groupId]);
        if ($owners === null) {
            return self::unavailable("The owner couldn't be read just now. Nothing was changed.");
        }
        if (!isset($owners[$groupId])) {
            return self::notFound();
        }
        ['owner_id' => $ownerId, 'living_rows' => $living] = $owners[$groupId];

        if ($ownerId !== null) {
            if (self::hidden($context)) {
                return self::notFound();
            }

            return $ownerId === $userId && $living === [$userId]
                ? 'complete'
                : self::error('bcc_conflict', 'This community has an owner.', 'has_owner');
        }

        return match (true) {
            $living === []        => 'free',
            $living === [$userId] => 'started',
            count($living) > 1    => self::error('bcc_conflict', 'More than one member is marked as the owner of this community.', 'several_owners'),
            default               => self::error('bcc_conflict', 'An appointment for another member is not finished yet.', 'other_member_started'),
        };
    }

    /** The writer said "unavailable"; is $userId the owner on both books all the same? */
    private static function isOwner(int $groupId, int $userId): bool
    {
        $owners = PeepSoGroupRepository::ownersOrUnknown([$groupId])[$groupId] ?? null;

        return $owners !== null && $owners['owner_id'] === $userId && $owners['living_rows'] === [$userId];
    }

    /**
     * A secret community that HAS an owner does not exist for administrators
     * outside it, as everywhere on the site (GroupsService::
     * resolveGroupAccess()). Without one, only its address stays unsaid.
     * Unreadable privacy reads as secret.
     */
    private static function hidden(?GroupContext $context): bool
    {
        return $context === null || $context->privacy === PeepSoPrivacy::Secret;
    }

    private static function takesAnOwner(GroupContext $context): bool
    {
        return $context->type === GroupType::User || $context->type === GroupType::Hall;
    }

    /**
     * Non-blocking, as the transfer's locks: contention is a retryable 409.
     *
     * @param callable(): (Appointment|AppointmentError) $work
     * @return Appointment|AppointmentError
     */
    private static function locked(string $key, callable $work): array
    {
        if (!AdvisoryLock::acquire($key, 0)) {
            return self::error('bcc_conflict', 'Please retry.', 'busy');
        }
        try {
            return $work();
        } finally {
            AdvisoryLock::release($key);
        }
    }

    /**
     * The ownership log: the member received a community, so their 30-day
     * wait starts, as after a transfer. There is no giver.
     */
    private static function startWait(int $userId, int $groupId): void
    {
        if (!Plugin::instance()->communityOwnershipLogRepository()->record($userId, $groupId, 'receive', null)) {
            Logger::error('[bcc-trust] custody ledger write failed — cooldown NOT armed', ['user_id' => $userId, 'group_id' => $groupId, 'event' => 'receive']);
        }
    }

    /**
     * @param list<int> $removed accounts that are gone and whose owner row went
     * @return bool false = the audit row could not be written; the change stands and says so
     */
    private static function audit(string $action, int $groupId, int $userId, array $removed, int $adminId): bool
    {
        $meta = ['group_id' => $groupId, 'owner_id' => $userId, 'removed_owner_ids' => $removed];
        if (AuditLogger::logChecked($action, $groupId, $meta, 'group', $adminId) !== null) {
            return true;
        }
        Logger::error('[bcc-trust] community owner changed but its checked audit could not be written', ['action' => $action] + $meta);

        return false;
    }

    /** @return Appointment */
    private static function appointment(int $groupId, int $userId, bool $auditDegraded): array
    {
        try {
            $owner = AdminValidatorReadService::users([$userId])[$userId] ?? null;
        } catch (RepositoryReadFailure) {
            $owner = null; // appointed all the same
        }

        return ['group_id' => $groupId, 'owner' => $owner, 'audit_degraded' => $auditDegraded];
    }

    /**
     * One answer for every reason, as on a transfer; the true one goes to the
     * server log only.
     *
     * @return AppointmentError
     */
    private static function ineligible(int $groupId, int $userId, int $adminId, string $trueReason): array
    {
        self::logRefusal($groupId, $userId, $adminId, $trueReason);

        return self::error('bcc_forbidden', "This member can't receive a community right now.", 'receiver_ineligible');
    }

    private static function logRefusal(int $groupId, int $userId, int $adminId, string $trueReason): void
    {
        Logger::info('[bcc-trust] community owner appointment denied — member ineligible', [
            'group_id'    => $groupId,
            'admin_id'    => $adminId,
            'user_id'     => $userId,
            'true_reason' => $trueReason,
        ]);
    }

    /** @return AppointmentError */
    private static function notFound(): array
    {
        return ['error' => 'bcc_not_found', 'message' => 'Community not found.'];
    }

    /** @return AppointmentError */
    private static function unavailable(string $message): array
    {
        return ['error' => 'bcc_unavailable', 'message' => $message];
    }

    /** @return AppointmentError */
    private static function error(string $code, string $message, string $reason): array
    {
        return ['error' => $code, 'message' => $message, 'data' => ['reason' => $reason]];
    }
}
