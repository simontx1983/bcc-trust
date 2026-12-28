<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Observability\DegradationMetrics;
use BCC\Core\PeepSo\PeepSoGroupWriter;
use BCC\Core\Permissions\Permissions;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\DelegatorGroupPageRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The delegator group of a validator page belongs to the page's ONE verified
 * operator, as the claims say it now.
 *
 *   Claims name     The group is owned by    Then
 *   nobody          somebody                 they become an ordinary member; nobody owns it
 *   nobody          nobody                   nothing
 *   one operator    the operator             nothing
 *   one operator    somebody else            released first, then the operator gets it
 *   one operator    nobody                   the operator gets it
 *   one operator    the operator, but only   finished: PeepSo's owner field and
 *                   on one of the two books  the owner's row both name them
 *   two operators, or a read failed          nothing, and it is counted
 *
 * OWNER RULING (2026-12-26): while nobody operates the page the group stays,
 * open or closed as it was, and no member is removed. Its name, posts, members
 * and minimum stake are never touched here.
 *
 *  - The claims alone decide. The page's own aligner also asks whether an
 *    owner has DEPARTED, because staff can hand a page over; a delegator group
 *    changes hands in no other way on the site (CommunityCustodyService and
 *    CommunityOwnerAppointmentService both refuse this kind).
 *  - The operator needs no stake to own it. One who isn't a member is added
 *    first; the verified claim is the gate for that write.
 *  - A ban in the group is not lifted, and a suspended operator gets nothing:
 *    the group waits without an owner.
 *  - Two owners on the group's own books (a former operator among them or not):
 *    this class doesn't choose. The group is counted as misaligned and waits
 *    until staff make all but one of them an ordinary member in PeepSo's
 *    member list of the group; the next run goes on from there.
 *  - The writes are bcc-core's (releaseOwner(), join(), appointOwner()), which
 *    hold the locks and look again before they write.
 *  - Cron only, like the page's aligner, which is its one caller.
 *
 * @phpstan-type Owners array{owner_id: int|null, living_rows: list<int>, gone_rows: list<int>}
 *
 * @package BCC\Trust\Onchain\Services
 */
final class DelegatorGroupOwnerAligner
{
    /** Groups the discovery looks at per run, and where it goes on. */
    public const DISCOVERY_BATCH  = 20;
    public const DISCOVERY_CURSOR = 'bcc_delegator_group_owner_cursor';

    public const AUDIT_RELEASED  = 'delegator_group_owner_released';
    public const AUDIT_APPOINTED = 'delegator_group_owner_appointed';
    /** The operator is banned in the group. Written once a month for the same two, not on every run. */
    public const AUDIT_BANNED    = 'delegator_group_owner_banned';

    public const OUTCOME_NOOP       = 'noop';
    public const OUTCOME_ALIGNED    = 'aligned';
    /** The claims or the group could not be read, or name two operators. */
    public const OUTCOME_UNKNOWN    = 'unknown';
    /** The group should have another owner and does not have them yet. */
    public const OUTCOME_MISALIGNED = 'misaligned';

    /**
     * Bring the owner of every delegator group of one page in line. Never
     * throws: a group's trouble must not hold its page back.
     *
     * @return self::OUTCOME_* the worst of its groups
     */
    public static function align(int $pageId): string
    {
        try {
            $outcome = self::alignPage($pageId);
        } catch (\Throwable $e) {
            Logger::error('[bcc-trust] delegator group owner: not aligned this time', ['page_id' => $pageId, 'error' => $e->getMessage()]);
            $outcome = self::OUTCOME_UNKNOWN;
        }
        // The page's own two counters: the health page says "an owner is not right".
        if ($outcome === self::OUTCOME_UNKNOWN) {
            DegradationMetrics::record('validator_relationships', 'page_owner_unknown');
        } elseif ($outcome === self::OUTCOME_MISALIGNED) {
            DegradationMetrics::record('validator_relationships', 'page_owner_misaligned');
        }

        return $outcome;
    }

    /**
     * Pages whose delegator group has the wrong owner, among the next
     * DISCOVERY_BATCH groups; a cursor walks all of them and wraps. Four
     * reads per run, however many groups. A run that can't read changes
     * nothing, and the next one looks at the same groups again.
     *
     * @return list<int>
     */
    public static function discover(): array
    {
        $pageOf = $claims = [];
        try {
            $pageOf = DelegatorGroupPageRepository::pagesOfGroupsAfter((int) get_option(self::DISCOVERY_CURSOR, 0), self::DISCOVERY_BATCH);
            $owners = PeepSoGroupRepository::ownersOrUnknown(array_keys($pageOf));
            $claims = ClaimRepository::ownerClaimsForPagesStrict(array_values(array_filter($pageOf)));
        } catch (RepositoryReadFailure) {
            $owners = null;
        }
        if ($owners === null) {
            DegradationMetrics::record('validator_relationships', 'page_owner_unknown');

            return [];
        }

        $pages = [];
        foreach ($pageOf as $groupId => $pageId) {
            $operators = array_values(array_unique(array_column($claims[$pageId] ?? [], 'user_id')));
            if ($pageId > 0 && isset($owners[$groupId]) && count($operators) < 2 && !self::isRight($owners[$groupId], $operators[0] ?? 0)) {
                $pages[$pageId] = $pageId;
            }
        }
        update_option(self::DISCOVERY_CURSOR, count($pageOf) < self::DISCOVERY_BATCH ? 0 : (int) array_key_last($pageOf), false);

        return array_values($pages);
    }

    /** @return self::OUTCOME_* */
    private static function alignPage(int $pageId): string
    {
        $groupIds = DelegatorGroupPageRepository::groupsOfPage($pageId);
        if ($groupIds === []) {
            return self::OUTCOME_NOOP;
        }
        $operator = ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId);
        $owners   = PeepSoGroupRepository::ownersOrUnknown($groupIds);
        if ($operator['state'] === ClaimRepository::OPERATOR_AMBIGUOUS || $owners === null) {
            return self::OUTCOME_UNKNOWN;
        }
        $operatorId = (int) $operator['user_id'];

        $outcomes = [];
        foreach ($owners as $groupId => $group) {
            $outcomes[] = self::isRight($group, $operatorId) ? self::OUTCOME_NOOP : self::alignGroup($pageId, $groupId, $group, $operatorId);
        }
        foreach ([self::OUTCOME_UNKNOWN, self::OUTCOME_MISALIGNED, self::OUTCOME_ALIGNED] as $worst) {
            if (in_array($worst, $outcomes, true)) {
                return $worst;
            }
        }

        return self::OUTCOME_NOOP;
    }

    /**
     * Everybody a group's two books name as its owner.
     *
     * @param Owners $group
     * @return list<int>
     */
    private static function named(array $group): array
    {
        $named = $group['living_rows'];
        if ($group['owner_id'] !== null) {
            $named[] = $group['owner_id'];
        }

        return array_values(array_unique($named));
    }

    /**
     * @param Owners $group
     * @param int    $operatorId 0 = nobody operates the page
     */
    private static function isRight(array $group, int $operatorId): bool
    {
        // Both books have to name them. Only the row is an appointment that
        // stopped halfway; only the field is a release that did.
        return array_values(array_unique($group['living_rows'])) === ($operatorId > 0 ? [$operatorId] : [])
            && $group['owner_id'] === ($operatorId > 0 ? $operatorId : null);
    }

    /**
     * @param Owners $group a group that is not right
     * @return self::OUTCOME_*
     */
    private static function alignGroup(int $pageId, int $groupId, array $group, int $operatorId): string
    {
        $named = self::named($group);
        if (count($named) > 1) {
            return self::notAligned('more than one owner', $pageId, $groupId, $operatorId);
        }
        // The operator's own name in the owner field, without their row, is
        // taken away first too: appointOwner() answers CONFLICT to it.
        if ($named !== [] && ($named !== [$operatorId] || $group['owner_id'] !== null)) {
            $outcome = PeepSoGroupWriter::releaseOwner($groupId, $named[0]);
            if ($outcome !== PeepSoGroupWriter::OUTCOME_DONE && !self::ownedBy($groupId, 0)) {
                return self::notAligned('the release answered ' . $outcome, $pageId, $groupId, $operatorId);
            }
            AuditLogger::log(self::AUDIT_RELEASED, $groupId, ['page_id' => $pageId, 'owner_id' => $named[0]], 'group', 0);
        }

        return $operatorId > 0 ? self::appoint($pageId, $groupId, $operatorId) : self::OUTCOME_ALIGNED;
    }

    /** @return self::OUTCOME_* */
    private static function appoint(int $pageId, int $groupId, int $operatorId): string
    {
        // Asked here too, before join() writes anything for them.
        $suspended = Permissions::suspensionState($operatorId, false);
        $status    = PeepSoGroupRepository::getMembershipStatusOrFail($operatorId, $groupId);
        if ($suspended === null || $status === false) {
            return self::OUTCOME_UNKNOWN;
        }
        if ($suspended || !ClaimRepository::accountExistsStrict($operatorId)) {
            return self::notAligned('the operator is suspended or gone', $pageId, $groupId, $operatorId);
        }
        if ($status === 'banned') {
            $seen = 'bcc_dg_owner_banned_' . $groupId . '_' . $operatorId;
            if (get_transient($seen) === false) {
                set_transient($seen, 1, 30 * DAY_IN_SECONDS);
                AuditLogger::log(self::AUDIT_BANNED, $groupId, ['page_id' => $pageId, 'owner_id' => $operatorId], 'group', 0);
            }

            return self::notAligned('the operator is banned in the group', $pageId, $groupId, $operatorId);
        }
        // The gate for this write is the verified operator claim, read fail-closed in alignPage().
        if (($status === null || !str_starts_with($status, 'member')) && !PeepSoGroupWriter::join($operatorId, $groupId)) {
            return self::notAligned('the operator could not be added', $pageId, $groupId, $operatorId);
        }

        ['outcome' => $outcome, 'removed' => $removed] = PeepSoGroupWriter::appointOwner($groupId, $operatorId);
        // "Unavailable" can mean that only the last look failed. Then this run
        // tells and records it: the next one sees nothing left to do.
        if ($outcome !== PeepSoGroupWriter::OUTCOME_DONE && !self::ownedBy($groupId, $operatorId)) {
            return self::notAligned('the appointment answered ' . $outcome, $pageId, $groupId, $operatorId);
        }
        AuditLogger::log(self::AUDIT_APPOINTED, $groupId, ['page_id' => $pageId, 'owner_id' => $operatorId, 'removed_owner_ids' => $removed], 'group', 0);
        Plugin::instance()->notificationDispatcher()->onCommunityOwnerAppointed($operatorId, $groupId);

        return self::OUTCOME_ALIGNED;
    }

    /** Read again after a write that could not say "done". 0 = nobody. */
    private static function ownedBy(int $groupId, int $userId): bool
    {
        $group = PeepSoGroupRepository::ownersOrUnknown([$groupId])[$groupId] ?? null;

        return $group !== null && self::isRight($group, $userId);
    }

    /** @return self::OUTCOME_MISALIGNED */
    private static function notAligned(string $why, int $pageId, int $groupId, int $operatorId): string
    {
        Logger::warning('[bcc-trust] delegator group owner not aligned: ' . $why, ['page_id' => $pageId, 'group_id' => $groupId, 'operator_id' => $operatorId]);

        return self::OUTCOME_MISALIGNED;
    }
}
