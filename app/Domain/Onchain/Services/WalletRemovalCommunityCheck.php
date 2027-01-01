<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Onchain\OnchainPlugin;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * After a member removed a wallet: does each of their wallet communities on
 * that chain still fit?
 *
 * {@see WalletRemovalCleanup} books one check per community once the wallet
 * is gone. A check looks at one member in one community, by the rules of the
 * regular check and under its lock, so another wallet that qualifies keeps
 * them in, and nobody is removed or told twice.
 *
 * Its own hook, not {@see NftGroupRevokeService::RECHECK_HOOK}: a check
 * already waiting there, hours away, must not stand in for this one.
 *
 * What it doesn't reach is left to the regular check: communities that are
 * not published, more than MOST of them, and whatever still can't be answered
 * after the last attempt.
 */
final class WalletRemovalCommunityCheck
{
    public const HOOK = 'bcc_wallet_removal_community_check';

    /** Communities of one member looked up at once. */
    private const MOST = 200;

    /** Seconds until the first check, and between the checks of one member. */
    private const FIRST_AFTER = 60;
    private const APART       = 30;

    private const QUEUE_GROUP = 'bcc-onchain';

    /**
     * Book a check for every wallet community on this chain the member is in
     * now. A deleted account has none.
     *
     * @return bool false when a check could not be booked: try again
     * @throws \RuntimeException when something could not be read: try again
     */
    public static function bookFor(int $userId, int $chainId): bool
    {
        if ($userId <= 0 || $chainId <= 0 || !ClaimRepository::accountExistsStrict($userId)) {
            return true;
        }

        $groupIds = PeepSoGroupRepository::getActiveMemberGroupIdsOrFail($userId, self::MOST);
        $gates    = $groupIds === null ? null : self::gatesOrUnknown($groupIds);
        if ($gates === null) {
            throw new \RuntimeException("the member's communities could not be read");
        }

        $booked = true;
        $at     = time() + self::FIRST_AFTER;
        foreach ($gates as $groupId => $gate) {
            if ($gate->chainId !== $chainId) {
                continue;
            }
            $booked = self::book($userId, $groupId, 0, $at) && $booked;
            $at    += self::APART;
        }

        return $booked;
    }

    /** The check. One that found no answer is tried again, a few times. */
    public static function run(int $userId, int $groupId, int $attempt = 0): void
    {
        try {
            $outcome = self::check($userId, $groupId);
        } catch (\Throwable $e) {
            Logger::warning('[bcc-onchain] community check after a wallet removal failed', [
                'user_id'     => $userId,
                'group_id'    => $groupId,
                'error_class' => get_class($e),
            ]);
            $outcome = 'unknown';
        }

        $wait  = in_array($outcome, NftGroupRevokeService::RECHECK_AGAIN, true) ? (NftGroupRevokeService::RECHECK_WAIT[$attempt] ?? null) : null;
        $again = $wait !== null && self::book($userId, $groupId, $attempt + 1, time() + $wait);

        Logger::info('[bcc-onchain] community check after a wallet removal', [
            'user_id'  => $userId,
            'group_id' => $groupId,
            'attempt'  => $attempt,
            'outcome'  => $outcome,
            'again'    => $again,
        ]);
    }

    private static function check(int $userId, int $groupId): string
    {
        if ($userId <= 0 || $groupId <= 0 || !ClaimRepository::accountExistsStrict($userId)) {
            return 'not_member';
        }

        // Both services take a read that failed for "no such community" or
        // "no member", which would end this. So ask first.
        $statuses = PeepSoGroupRepository::findUserMembershipStatuses($userId, [$groupId]);
        if ($statuses === null) {
            return 'unknown';
        }
        if (!str_starts_with($statuses[$groupId] ?? '', 'member')) {
            return 'not_member';
        }

        $gates = self::gatesOrUnknown([$groupId]);
        if ($gates === null) {
            return 'unknown';
        }

        return match (true) {
            ($gates[$groupId] ?? null) instanceof \BCC\Trust\Onchain\ValueObjects\GatedGroupConfig
                => OnchainPlugin::instance()->nftGroupRevokeService()->recheckMember($userId, $groupId, true),
            isset($gates[$groupId])
                => OnchainPlugin::instance()->validatorGroupRevokeService()->recheckMember($userId, $groupId),
            default => 'no_wallet_community',
        };
    }

    /**
     * Those of these communities that need a wallet, by group id. A community
     * is of one kind: both kinds are read from the same stored value.
     *
     * @param list<int> $groupIds
     * @return array<int, \BCC\Trust\Onchain\ValueObjects\GatedGroupConfig|\BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig>|null null: could not be read
     */
    private static function gatesOrUnknown(array $groupIds): ?array
    {
        $holders    = GatedGroupRepository::findManyByGroupIdsOrUnknown($groupIds);
        $delegators = $holders === null ? null : ValidatorGroupRepository::findManyByGroupIdsOrUnknown($groupIds);

        return $delegators === null ? null : $holders + $delegators;
    }

    /** False when it isn't waiting afterwards. The same check waiting already is enough. */
    private static function book(int $userId, int $groupId, int $attempt, int $at): bool
    {
        $args = [$userId, $groupId, $attempt];
        if (wp_next_scheduled(self::HOOK, $args) === false) {
            AsyncDispatcher::scheduleSingle($at, self::HOOK, $args, self::QUEUE_GROUP);
        }

        return wp_next_scheduled(self::HOOK, $args) !== false;
    }
}
