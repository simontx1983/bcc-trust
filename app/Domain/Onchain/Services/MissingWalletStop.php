<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Repositories\OptionClaimRepository;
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
 * and the check would empty the communities. So before the first such removal
 * people are counted, at three levels: this community, everybody the check
 * looks after on its chain, and everybody it looks after at all. Above a
 * limit nobody there is removed for this reason until a person has looked.
 * Every other reason goes on.
 *
 * The two wider levels are there for small communities: one of four can never
 * be over a limit of its own, five hundred of them together are. One badly
 * hit community counts towards its chain and the total too, and can hold back
 * the others. That only ever keeps people in.
 *
 * One object is one run, made after the check took its lock. It decides once
 * per community, makes the wider count once, and only ever lets through the
 * people it counted then, so a table that breaks half-way through a run can't
 * add anybody.
 *
 * Staff can let the members of a stopped community, or of all communities on
 * a chain, through (`wp bcc-trust community-wallet-stop allow`). That
 * permission names the members who were shown, per community. They are taken
 * out of both numbers of every count, and anybody else is held against the
 * limits as if the permission didn't exist.
 *
 * ⚠ Its option is read and written only under the check's own lock
 * ({@see LOCKS}); reading it for display needs none. One option per check,
 * because the two checks have two locks.
 *
 * @phpstan-type Stopped array{members: int, without: int, since: int, more?: true}
 * @phpstan-type Allowed array{ids: list<int>, until: int}
 * @phpstan-type State array{stopped: array<int, Stopped>, allowed: array<int, Allowed>, chains: array<int, Stopped>, all: Stopped|null}
 * @phpstan-type Wide array{who: array<int, array<int, true>>, chains: array<int, Stopped>, all: Stopped|null}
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

    /**
     * When it is too many, per level: fewer people than `few` never are,
     * unless they are more than `share` of everybody there, and `many` always
     * are, however many there are.
     */
    private const COMMUNITY = ['few' => 5, 'share' => 0.25, 'many' => 50];
    private const CHAIN     = ['few' => 5, 'share' => 0.25, 'many' => 50];
    private const ALL       = ['few' => 5, 'share' => 0.25, 'many' => 50];

    /** Longest a permission lasts. */
    private const ALLOWED_FOR = 7 * DAY_IN_SECONDS;

    private const OPTION = 'bcc_trust_missing_wallet_stop_';

    /** @var array<int, array<int, true>> community => the members who may go in this run */
    private array $mayGo = [];

    /** @var State|null as stored, read once: nobody else writes it while the check holds its lock */
    private ?array $state = null;

    /** @var Wide|false|null null: not counted yet; false: could not be counted */
    private array|false|null $wide = null;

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
        $state = $this->state();
        if (isset($state['stopped'][$groupId]) || isset($state['allowed'][$groupId])) {
            $this->mayGo[$groupId] ??= $this->decide($groupId, $chainId);
        }
    }

    /**
     * The run is over. A stopped chain, or a stop for everything, is counted
     * again if this run had no reason to: that is how it leaves the list.
     *
     * @return array{held_no_wallet: int, wallet_counts_failed: int} for the run's log line
     */
    public function finish(): array
    {
        $state = $this->state();
        if ($state['chains'] !== [] || $state['all'] !== null) {
            $this->wide();
        }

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

        $state  = $this->state();
        $before = $state;

        // The permission only gets shorter: whoever has a wallet again, or
        // was removed, is off it for good.
        $allowed = array_values(array_intersect(self::allowedIn($state, $groupId), $without));
        unset($state['allowed'][$groupId]);
        if ($allowed !== []) {
            $state['allowed'][$groupId] = ['ids' => $allowed, 'until' => $before['allowed'][$groupId]['until']];
        }

        $others  = array_values(array_diff($without, $allowed));
        $stopped = self::stopIfTooMany(self::COMMUNITY, count($others), $members - count($allowed), $before['stopped'][$groupId] ?? null);
        unset($state['stopped'][$groupId]);
        if ($stopped !== null) {
            $state['stopped'][$groupId] = $stopped;
        }

        $this->save($state);
        if ($stopped !== null && !isset($before['stopped'][$groupId])) {
            $this->warn('community', ['group_id' => $groupId] + $stopped);
        }

        if ($others === []) {
            return array_fill_keys($allowed, true);
        }

        $wide = $this->wide();
        if ($wide === null) {
            return [];
        }
        if ($stopped !== null || isset($wide['chains'][$chainId]) || $wide['all'] !== null) {
            return array_fill_keys($allowed, true);
        }

        return array_fill_keys($allowed, true)
            + array_intersect_key(array_fill_keys($others, true), $wide['who'][$groupId] ?? []);
    }

    /**
     * The count over every community of this check, once per run: who has no
     * wallet, and whether that is too many on a chain or altogether. People
     * are counted, not memberships.
     *
     * Every chain's entry in the list is written anew from this one count.
     *
     * @return Wide|null null when it could not be counted
     */
    private function wide(): ?array
    {
        if ($this->wide !== null) {
            return $this->wide === false ? null : $this->wide;
        }

        try {
            $everybody = WalletRepository::countRemovablePeopleByChainOrThrow($this->check);
            $rows      = self::withoutWalletEverywhereOrThrow($this->check, array_keys($everybody['chains']));
        } catch (RepositoryReadFailure) {
            $this->failedCounts++;
            $this->wide = false;
            return null;
        }

        $state   = $this->state();
        $before  = $state;
        $who     = [];
        $named   = []; // community => the members a permission names
        $allowed = []; // chain => people with a permission; 0 is everything
        $others  = []; // chain => people without one
        foreach ($rows as $row) {
            $who[$row['group_id']][$row['user_id']] = true;
            $named[$row['group_id']] ??= array_fill_keys(self::allowedIn($state, $row['group_id']), true);
            $hasPermission = isset($named[$row['group_id']][$row['user_id']]);
            foreach ([0, $row['chain_id']] as $level) {
                if ($hasPermission) {
                    $allowed[$level][$row['user_id']] = true;
                } else {
                    $others[$level][$row['user_id']] = true;
                }
            }
        }
        // Somebody is taken out of a level only if everything they lack a
        // wallet for there is covered by a permission.
        $stop = static fn (array $limit, int $level, int $people, ?array $was): ?array => self::stopIfTooMany(
            $limit,
            count($others[$level] ?? []),
            $people - count(array_diff_key($allowed[$level] ?? [], $others[$level] ?? [])),
            $was
        );

        $state['chains'] = [];
        if (count($rows) > WalletRepository::MEMBERS_WITHOUT_WALLET_MAX) {
            // The list was cut off, so it says nothing about a single chain,
            // and its length is no count: `more` says so.
            $state['all'] = [
                'members' => $everybody['all'],
                'without' => WalletRepository::MEMBERS_WITHOUT_WALLET_MAX,
                'since'   => $before['all']['since'] ?? time(),
                'more'    => true,
            ];
        } else {
            $state['all'] = $stop(self::ALL, 0, $everybody['all'], $before['all']);
            foreach ($everybody['chains'] as $chainId => $people) {
                $stopped = $stop(self::CHAIN, $chainId, $people, $before['chains'][$chainId] ?? null);
                if ($stopped !== null) {
                    $state['chains'][$chainId] = $stopped;
                }
            }
        }

        $this->save($state);
        foreach (array_diff_key($state['chains'], $before['chains']) as $chainId => $stopped) {
            $this->warn('chain', ['chain_id' => $chainId] + $stopped);
        }
        if ($state['all'] !== null && $before['all'] === null) {
            $this->warn('everything', $state['all']);
        }

        return $this->wide = ['who' => $who, 'chains' => $state['chains'], 'all' => $state['all']];
    }

    /**
     * @param array{few: int, share: float, many: int} $limit
     * @param int $members everybody there the check could remove
     * @param Stopped|null $was its entry so far
     * @return Stopped|null null when it is not too many
     */
    private static function stopIfTooMany(array $limit, int $without, int $members, ?array $was): ?array
    {
        $tooMany = $without >= $limit['many']
            || ($without >= $limit['few'] && $without > $members * $limit['share']);

        return $tooMany ? ['members' => $members, 'without' => $without, 'since' => $was['since'] ?? time()] : null;
    }

    /** @param array<string, int|true> $counts */
    private function warn(string $level, array $counts): void
    {
        Logger::warning('[bcc-trust] community check stopped: too many members without a wallet at once', [
            'check'   => $this->check,
            'stopped' => $level,
        ] + $counts);
    }

    /**
     * @param State $state
     * @return list<int> the members of this community a permission names
     */
    private static function allowedIn(array $state, int $groupId): array
    {
        $allowed = $state['allowed'][$groupId] ?? null;

        return $allowed !== null && $allowed['until'] > time() ? $allowed['ids'] : [];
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
     * The same question for every community of a check on these chains.
     *
     * @param self::HOLDERS|self::DELEGATORS $check
     * @param list<int> $chainIds
     * @return list<array{chain_id: int, group_id: int, user_id: int}> one row
     *         more than MEMBERS_WITHOUT_WALLET_MAX when there are more
     * @throws RepositoryReadFailure
     */
    public static function withoutWalletEverywhereOrThrow(string $check, array $chainIds): array
    {
        $chains = [];
        foreach ($chainIds as $chainId) {
            $chains[$chainId] = ChainRepository::findByIdAnyStateStrict($chainId);
        }

        return $chains === [] ? [] : WalletRepository::removableWithoutWalletOnChainsOrThrow($check, $chains);
    }

    /**
     * Let these members go although it is stopped. The caller holds the
     * check's lock and has just seen that none of them has a wallet.
     *
     * @param self::HOLDERS|self::DELEGATORS $check
     * @param array<int, list<int>> $members community => who may go
     * @return int|null when the permission ends, or null when it was not stored
     */
    public static function allow(string $check, array $members): ?int
    {
        $state = self::stored($check);
        $until = time() + self::ALLOWED_FOR;
        foreach ($members as $groupId => $userIds) {
            $state['allowed'][$groupId] = ['ids' => $userIds, 'until' => $until];
        }
        update_option(self::OPTION . $check, $state, false);

        return self::stored($check) === $state ? $until : null;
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
     * What is stopped, of both checks: ids and counts only. `stopped` says
     * whether it is one community, everything on one chain (one entry,
     * however many communities) or everything.
     *
     * A community that was deleted, unpublished or is no longer gated is
     * never checked again and would stay for good, so it is left out here.
     * When that can't be read, everything is listed. `allowed` is how many
     * may go anyway; permissions are per community, so only a community has it.
     *
     * @return list<array{check: string, stopped: string, group_id: int|null, chain_id: int|null, members: int, without_wallet: int|string, stopped_since: string, allowed: int|null}>
     */
    public static function stopped(): array
    {
        $out = [];
        foreach (array_keys(self::LOCKS) as $check) {
            $state = self::normalized(get_option(self::OPTION . $check, []));
            if ($state['all'] !== null) {
                $out[] = self::entry($check, 'everything', null, null, $state['all'], null);
            }
            foreach ($state['chains'] as $chainId => $entry) {
                $out[] = self::entry($check, 'chain', null, $chainId, $entry, null);
            }

            $ids = array_keys($state['stopped']);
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
                $out[] = self::entry($check, 'community', $groupId, ($gates[$groupId] ?? null)?->chainId, $entry, count(self::allowedIn($state, $groupId)));
            }
        }

        return $out;
    }

    /**
     * @param Stopped $entry
     * @return array{check: string, stopped: string, group_id: int|null, chain_id: int|null, members: int, without_wallet: int|string, stopped_since: string, allowed: int|null}
     */
    private static function entry(string $check, string $level, ?int $groupId, ?int $chainId, array $entry, ?int $allowed): array
    {
        return [
            'check'          => $check,
            'stopped'        => $level,
            'group_id'       => $groupId,
            'chain_id'       => $chainId,
            'members'        => $entry['members'],
            'without_wallet' => isset($entry['more']) ? 'more than ' . $entry['without'] . ' (the list ends there)' : $entry['without'],
            'stopped_since'  => gmdate('c', $entry['since']),
            'allowed'        => $allowed,
        ];
    }

    /**
     * System Health block. Hooked to: bcc_system_health
     *
     * @param array<string, mixed> $health
     * @return array<string, mixed>
     */
    public static function addHealth(array $health): array
    {
        $health['communities_stopped_missing_wallets'] = self::stopped();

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
        if (self::stopped() !== []) {
            $items[] = [
                'id'      => 'communities.missing_wallets',
                'source'  => 'BCC Communities',
                'level'   => 'warning',
                'message' => 'Unusually many community members have no wallet all at once. Nobody is removed for that until you have looked. The numbers are on the System Health page.',
            ];
        }

        return $items;
    }

    /** @return State this run's copy, read from the database the first time */
    private function state(): array
    {
        return $this->state ??= self::stored($this->check);
    }

    /** @param State $state */
    private function save(array $state): void
    {
        if ($state !== $this->state) {
            update_option(self::OPTION . $this->check, $state, false);
            $this->state = $state;
        }
    }

    /**
     * What the database says NOW, for whoever is about to change it under the
     * lock. get_option() would answer with what this process read earlier,
     * and a permission given since then would be written over.
     *
     * @return State
     */
    private static function stored(string $check): array
    {
        OptionClaimRepository::forgetOptionCache(self::OPTION . $check);

        return self::normalized(get_option(self::OPTION . $check, []));
    }

    /**
     * Anything malformed is dropped.
     *
     * @return State
     */
    private static function normalized(mixed $raw): array
    {
        $state = ['stopped' => [], 'allowed' => [], 'chains' => [], 'all' => null];
        if (!is_array($raw)) {
            return $state;
        }
        foreach (['stopped', 'chains'] as $list) {
            foreach (is_array($raw[$list] ?? null) ? $raw[$list] : [] as $id => $entry) {
                $counts = self::counts($entry);
                if (is_int($id) && $counts !== null) {
                    $state[$list][$id] = $counts;
                }
            }
        }
        $state['all'] = self::counts($raw['all'] ?? null);
        foreach (is_array($raw['allowed'] ?? null) ? $raw['allowed'] : [] as $groupId => $entry) {
            if (is_int($groupId) && is_array($entry) && is_array($entry['ids'] ?? null) && isset($entry['until'])) {
                $state['allowed'][$groupId] = ['ids' => array_values(array_map('intval', $entry['ids'])), 'until' => (int) $entry['until']];
            }
        }

        return $state;
    }

    /** @return Stopped|null */
    private static function counts(mixed $entry): ?array
    {
        if (!is_array($entry) || !isset($entry['members'], $entry['without'], $entry['since'])) {
            return null;
        }
        $counts = ['members' => (int) $entry['members'], 'without' => (int) $entry['without'], 'since' => (int) $entry['since']];
        if (!empty($entry['more'])) {
            $counts['more'] = true;
        }

        return $counts;
    }
}
