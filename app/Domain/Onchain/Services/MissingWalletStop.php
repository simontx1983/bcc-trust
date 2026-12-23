<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stops a community check that is about to remove many members at once for
 * "no verified wallet on this chain".
 *
 * That answer comes from our own tables alone. If those are wrong (rows lost,
 * a chain's prefix or id changed) it is wrong for everybody at the same time,
 * and the check would empty the community. So before the first such removal
 * the whole community is counted, and above the limit nobody is removed for
 * this reason until a person has looked. Every other reason goes on.
 *
 * One object is one run. It decides once per community and only ever lets
 * through the members it counted then, so a table that breaks half-way through
 * a run can't add anybody.
 *
 * Staff can let a stopped community through (`wp bcc-trust
 * community-wallet-stop allow`). That permission names the members who were
 * shown; anybody else is counted against the limit as if it didn't exist.
 *
 * ⚠ Its option is read and written only under the check's own lock
 * ({@see LOCKS}); reading it for display needs none. One option per check,
 * because the two checks have two locks.
 *
 * @phpstan-type Stopped array{members: int, without: int, since: int}
 * @phpstan-type Allowed array{ids: list<int>, until: int}
 * @phpstan-type State array{stopped: array<int, Stopped>, allowed: array<int, Allowed>}
 */
final class MissingWalletStop
{
    public const HOLDERS    = 'holders';
    public const DELEGATORS = 'delegators';

    /** Whoever changes a check's state holds this lock. */
    public const LOCKS = [
        self::HOLDERS    => NftGroupRevokeService::SWEEP_LOCK,
        self::DELEGATORS => ValidatorGroupRevokeService::SWEEP_LOCK,
    ];

    /** Fewer members than this never stop a check… */
    private const FEW = 5;
    /** …unless they are more than this share of the community… */
    private const SHARE = 0.25;
    /** …and this many always do, however large it is. */
    private const MANY = 50;

    /** Longest a permission lasts. */
    private const ALLOWED_FOR = 7 * DAY_IN_SECONDS;

    private const OPTION = 'bcc_trust_missing_wallet_stop_';

    /** @var array<int, array<int, true>> community => the members who may go in this run */
    private array $mayGo = [];

    private int $failedCounts = 0;

    /** @var array<string, true> "community:member" kept back in this run */
    private array $heldBack = [];

    /** @param self::HOLDERS|self::DELEGATORS $check */
    public function __construct(private readonly string $check)
    {
    }

    /**
     * May this member, who has no wallet on the chain, be removed now?
     *
     * The first question about a community counts it.
     */
    public function mayRemove(int $userId, int $groupId, int $chainId): bool
    {
        $this->mayGo[$groupId] ??= $this->decide($groupId, $chainId);
        if (isset($this->mayGo[$groupId][$userId])) {
            return true;
        }
        $this->heldBack[$groupId . ':' . $userId] = true;

        return false;
    }

    /**
     * The check reached this community. One that is stopped, or has a
     * permission, is counted now even if nobody without a wallet turns up:
     * that is how it leaves the list by itself.
     */
    public function visit(int $groupId, int $chainId): void
    {
        $state = self::state($this->check);
        if (isset($state['stopped'][$groupId]) || isset($state['allowed'][$groupId])) {
            $this->mayGo[$groupId] ??= $this->decide($groupId, $chainId);
        }
    }

    /**
     * For the run's log line.
     *
     * @return array{held_no_wallet: int, wallet_counts_failed: int}
     */
    public function stats(): array
    {
        return ['held_no_wallet' => count($this->heldBack), 'wallet_counts_failed' => $this->failedCounts];
    }

    /** @return array<int, true> the members who may go in this run */
    private function decide(int $groupId, int $chainId): array
    {
        try {
            $without = self::withoutWalletOrThrow($groupId, $chainId);
            $members = $without === [] ? 0 : WalletRepository::countRemovableMembersOrThrow($groupId);
        } catch (RepositoryReadFailure) {
            // Not counted: nobody goes, and nothing is learned about the list.
            $this->failedCounts++;
            return [];
        }

        $state  = self::state($this->check);
        $before = $state;

        // The permission only gets shorter: whoever has a wallet again, or
        // was removed, is off it for good.
        $allowed = self::stillAllowed($state, $groupId, $without);
        unset($state['allowed'][$groupId]);
        if ($allowed !== []) {
            $state['allowed'][$groupId] = ['ids' => $allowed, 'until' => $before['allowed'][$groupId]['until']];
        }

        $others  = array_values(array_diff($without, $allowed));
        $stopped = self::tooMany(count($others), $members);
        unset($state['stopped'][$groupId]);
        if ($stopped) {
            $since = $before['stopped'][$groupId]['since'] ?? time();
            $state['stopped'][$groupId] = ['members' => $members, 'without' => count($others), 'since' => $since];
        }

        if ($state !== $before) {
            self::save($this->check, $state);
        }
        if ($stopped && !isset($before['stopped'][$groupId])) {
            Logger::warning('[bcc-trust] community check stopped: too many members without a wallet at once', [
                'check'    => $this->check,
                'group_id' => $groupId,
                'members'  => $members,
                'without'  => count($others),
            ]);
        }

        return array_fill_keys($stopped ? $allowed : $without, true);
    }

    /** @param int $members everybody the check could remove */
    private static function tooMany(int $without, int $members): bool
    {
        return $without >= self::MANY
            || ($without >= self::FEW && $without > $members * self::SHARE);
    }

    /**
     * @param State $state
     * @param list<int> $without
     * @return list<int>
     */
    private static function stillAllowed(array $state, int $groupId, array $without): array
    {
        $allowed = $state['allowed'][$groupId] ?? null;
        if ($allowed === null || $allowed['until'] <= time()) {
            return [];
        }

        return array_values(array_intersect($allowed['ids'], $without));
    }

    /**
     * Everybody the check could remove who has no wallet it would accept.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public static function withoutWalletOrThrow(int $groupId, int $chainId): array
    {
        return WalletRepository::removableMembersWithoutWalletOrThrow(
            $groupId,
            $chainId,
            ChainRepository::findByIdAnyStateStrict($chainId)
        );
    }

    /**
     * Let these members go although the community is stopped. The caller holds
     * the check's lock and has just seen that none of them has a wallet.
     *
     * @param self::HOLDERS|self::DELEGATORS $check
     * @param list<int> $userIds
     * @return int when the permission ends
     */
    public static function allow(string $check, int $groupId, array $userIds): int
    {
        $state = self::state($check);
        $until = time() + self::ALLOWED_FOR;
        $state['allowed'][$groupId] = ['ids' => $userIds, 'until' => $until];
        self::save($check, $state);

        return $until;
    }

    /**
     * The chain of a community of this check, or null when it isn't one.
     *
     * @param self::HOLDERS|self::DELEGATORS $check
     */
    public static function chainOf(string $check, int $groupId): ?int
    {
        $config = $check === self::HOLDERS
            ? GatedGroupRepository::getGateConfig($groupId)
            : ValidatorGroupRepository::getGateConfig($groupId);

        return $config?->chainId;
    }

    /**
     * The stopped communities of both checks, ids and counts only.
     *
     * One that was deleted, unpublished or is no longer gated is never
     * checked again and would stay for good, so it is left out here. When
     * that can't be read, everything is listed.
     *
     * @return list<array{check: string, group_id: int, members: int, without_wallet: int, stopped_since: string, allowed: int}>
     */
    public static function stoppedCommunities(): array
    {
        $out = [];
        foreach (array_keys(self::LOCKS) as $check) {
            $state = self::state($check);
            $ids   = array_keys($state['stopped']);
            if ($ids === []) {
                continue;
            }
            $gates     = $check === self::HOLDERS
                ? GatedGroupRepository::findManyByGroupIdsOrUnknown($ids)
                : ValidatorGroupRepository::findManyByGroupIdsOrUnknown($ids);
            $published = PeepSoGroupRepository::findPublishedIdentitiesOrUnknown($ids);

            foreach ($state['stopped'] as $groupId => $entry) {
                if (($gates !== null && !isset($gates[$groupId])) || ($published !== null && !isset($published[$groupId]))) {
                    continue;
                }
                $allowed = $state['allowed'][$groupId] ?? null;
                $out[]   = [
                    'check'          => $check,
                    'group_id'       => $groupId,
                    'members'        => $entry['members'],
                    'without_wallet' => $entry['without'],
                    'stopped_since'  => gmdate('c', $entry['since']),
                    'allowed'        => $allowed !== null && $allowed['until'] > time() ? count($allowed['ids']) : 0,
                ];
            }
        }

        return $out;
    }

    /**
     * System Health block. Hooked to: bcc_system_health
     *
     * @param array<string, mixed> $health
     * @return array<string, mixed>
     */
    public static function addHealth(array $health): array
    {
        $health['communities_stopped_missing_wallets'] = self::stoppedCommunities();

        return $health;
    }

    /**
     * Admin notification, while there is one. Hooked to: bcc_admin_notifications
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function addNotification(array $items): array
    {
        $count = count(self::stoppedCommunities());
        if ($count > 0) {
            $items[] = [
                'id'      => 'communities.missing_wallets',
                'source'  => 'BCC Communities',
                'level'   => 'warning',
                'message' => sprintf(
                    $count === 1
                        ? '%d community has unusually many members without a wallet. Nobody is removed for that until you have looked. The numbers are on the System Health page.'
                        : '%d communities have unusually many members without a wallet. Nobody is removed for that until you have looked. The numbers are on the System Health page.',
                    $count
                ),
            ];
        }

        return $items;
    }

    /**
     * The stored state; anything malformed is dropped.
     *
     * @return State
     */
    private static function state(string $check): array
    {
        $raw   = get_option(self::OPTION . $check, []);
        $state = ['stopped' => [], 'allowed' => []];
        if (!is_array($raw)) {
            return $state;
        }
        foreach (is_array($raw['stopped'] ?? null) ? $raw['stopped'] : [] as $groupId => $entry) {
            if (is_int($groupId) && is_array($entry) && isset($entry['members'], $entry['without'], $entry['since'])) {
                $state['stopped'][$groupId] = ['members' => (int) $entry['members'], 'without' => (int) $entry['without'], 'since' => (int) $entry['since']];
            }
        }
        foreach (is_array($raw['allowed'] ?? null) ? $raw['allowed'] : [] as $groupId => $entry) {
            if (is_int($groupId) && is_array($entry) && is_array($entry['ids'] ?? null) && isset($entry['until'])) {
                $state['allowed'][$groupId] = ['ids' => array_values(array_map('intval', $entry['ids'])), 'until' => (int) $entry['until']];
            }
        }

        return $state;
    }

    /** @param State $state */
    private static function save(string $check, array $state): void
    {
        update_option(self::OPTION . $check, $state, false);
    }
}
