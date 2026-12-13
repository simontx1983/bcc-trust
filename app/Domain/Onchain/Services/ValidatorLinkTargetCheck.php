<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Repositories\PublicIndexRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\PagePowerReadRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * May staff link this member as a validator's owner? Asked INSIDE the link's
 * run, so a typo cannot create an owner that blocks real claims and a
 * restricted account never receives page powers.
 *
 * Every read is fail-closed (anything not known to be fine refuses):
 *  - the account exists (wp_users, read strictly: a failed read refuses);
 *  - the suspension state is KNOWN not suspended (core's tri-state; an
 *    unknown state refuses);
 *  - the PeepSo role is not one that holds no member powers: awaiting email
 *    validation, awaiting approval, or banned (PublicIndexRepository's
 *    UNLISTED_ROLES, the same set PeepSo's own member listing excludes).
 *    PeepSo not loaded, or an unreadable role, refuses.
 *
 * @package BCC\Trust\Onchain\Services
 */
final class ValidatorLinkTargetCheck
{
    public static function eligible(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            if (!ClaimRepository::accountExistsStrict($userId)) {
                return false;
            }
        } catch (RepositoryReadFailure) {
            return false;
        }
        if (\BCC\Core\Permissions\Permissions::suspensionState($userId, false) !== false) {
            return false;
        }
        if (!class_exists('PeepSoUser')) {
            return false;
        }
        try {
            $role = (string) \PeepSoUser::get_instance($userId)->get_user_role();
        } catch (\Throwable) {
            return false;
        }

        return self::eligibleRole($role);
    }

    /**
     * The same account/role/suspension facts for a bounded list. This reads
     * directly for the invocation; it does not seed a write-authority cache.
     *
     * @param list<int> $userIds
     * @return array<int,bool>
     * @throws RepositoryReadFailure
     */
    public static function eligibleMany(array $userIds): array
    {
        if (!class_exists('PeepSoUser')) {
            return [];
        }
        $roles = PagePowerReadRepository::accountRoles($userIds);
        $suspended = \BCC\Trust\Core\Plugin::instance()->userInfoRepository()->suspendedAmongOrUnknown($userIds);
        if ($suspended === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Member suspension facts are unavailable.');
        }
        $out = [];
        foreach ($userIds as $id) {
            $out[$id] = isset($roles[$id]) && self::eligibleRole($roles[$id]) && !in_array($id, $suspended, true);
        }
        return $out;
    }

    /** Same eligibility reducer, with strict bounded content-safety facts.
     * @param list<int> $userIds
     * @return array<int,bool>|null
     */
    public static function eligibleManyStrict(array $userIds): ?array
    {
        if (count($userIds) > 100
            || array_filter($userIds, static fn(mixed $id): bool => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== $id) !== []) {
            return null;
        }
        $ids = array_values(array_unique($userIds));
        if ($ids === []) {
            return [];
        }
        if (!class_exists('PeepSoUser')) {
            return null;
        }
        try {
            $roles = PagePowerReadRepository::accountRoles($ids);
        } catch (RepositoryReadFailure) {
            return null;
        }
        $suspended = \BCC\Trust\Core\Plugin::instance()->userInfoRepository()->suspendedAmongStrictOrUnknown($ids);
        if ($suspended === null) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = isset($roles[$id]) && self::eligibleRole($roles[$id]) && !in_array($id, $suspended, true);
        }
        return $out;
    }

    /**
     * Invocation-only authority facts for the page-power pair bound. One
     * strict role query is shared by at most five strict suspension chunks.
     * The content-safety helper keeps its separate 100-actor bound.
     *
     * @param list<int> $userIds
     * @return array<int,bool>|null
     */
    public static function eligibleManyForPagePowersStrict(array $userIds): ?array
    {
        if (count($userIds) > PagePowerReadRepository::MAX_PAIRS
            || array_filter($userIds, static function (mixed $id): bool {
                $parsed = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                return $parsed === false || $parsed !== $id;
            }) !== []
        ) {
            return null;
        }
        $ids = array_values(array_unique($userIds));
        if ($ids === []) {
            return [];
        }
        if (!class_exists('PeepSoUser')) {
            return null;
        }
        try {
            $roles = PagePowerReadRepository::accountRoles($ids);
        } catch (RepositoryReadFailure) {
            return null;
        }
        $userInfo = \BCC\Trust\Core\Plugin::instance()->userInfoRepository();
        $suspended = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $known = $userInfo->suspendedAmongStrictOrUnknown($chunk);
            if ($known === null) {
                return null;
            }
            foreach ($known as $id) {
                $suspended[$id] = true;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = isset($roles[$id]) && self::eligibleRole($roles[$id]) && !isset($suspended[$id]);
        }
        return $out;
    }

    private static function eligibleRole(string $role): bool
    {
        return $role !== '' && !in_array($role, PublicIndexRepository::UNLISTED_ROLES, true);
    }
}
