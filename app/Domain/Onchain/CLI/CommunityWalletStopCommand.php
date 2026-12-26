<?php
/**
 * `wp bcc-trust community-wallet-stop` — see where a check has stopped
 * because unusually many members have no wallet on their chain (in one
 * community, on one chain, everywhere), and let those members go after
 * somebody has looked.
 *
 * PRIVACY: `list` prints community ids and counts. `allow` prints member ids,
 * because whoever says yes must see whom it is about; never an address.
 *
 * @package BCC\Trust\Onchain\CLI
 */

namespace BCC\Trust\Onchain\CLI;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Services\MissingWalletStop;

if (!defined('ABSPATH')) {
    exit;
}

final class CommunityWalletStopCommand
{
    /** Seconds to wait for a check that is running. */
    private const LOCK_WAIT = 30;

    /**
     * List what is stopped.
     *
     * @subcommand list
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function list_(array $args, array $assoc): void
    {
        $rows = MissingWalletStop::stopped();
        if ($rows === []) {
            \WP_CLI::success('Nothing is stopped.');
            return;
        }
        foreach ($rows as $row) {
            $where = match ($row['stopped']) {
                'community' => 'Community ' . $row['group_id'],
                'chain'     => 'All communities on chain ' . $row['chain_id'],
                default     => 'All communities',
            };
            \WP_CLI::log(sprintf(
                '%s (%s): %s of %d members have no wallet, stopped since %s%s.',
                $where,
                $row['check'],
                $row['without_wallet'],
                $row['members'],
                $row['stopped_since'],
                $row['allowed'] === null ? '' : ', ' . $row['allowed'] . ' allowed to go'
            ));
        }
    }

    /**
     * Let the members without a wallet be removed: from one community, or
     * from every community on one chain.
     *
     * Shows them and asks. The next regular checks then remove those who
     * still have no wallet. Anybody else is not covered. Lasts 7 days.
     *
     * There is no way to say yes for all chains at once: when that many
     * have no wallet, the wallet table is the first thing to look at.
     *
     * ## OPTIONS
     *
     * [<community_id>]
     * : The community.
     *
     * [--chain=<chain_id>]
     * : Instead of one community: every community of the check on this chain.
     *
     * --check=<check>
     * : holders or delegators, as `list` prints it.
     *
     * --approver=<name>
     * : Who approved this. Kept in the audit log.
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function allow(array $args, array $assoc): void
    {
        $groupId  = (int) ($args[0] ?? 0);
        $chainId  = (int) ($assoc['chain'] ?? 0);
        $check    = (string) ($assoc['check'] ?? '');
        $approver = trim((string) ($assoc['approver'] ?? ''));
        if (($groupId > 0) === ($chainId > 0) || !in_array($check, [MissingWalletStop::HOLDERS, MissingWalletStop::DELEGATORS], true) || $approver === '') {
            \WP_CLI::error('Usage: wp bcc-trust community-wallet-stop allow (<community_id> | --chain=<chain_id>) --check=<holders|delegators> --approver=<name>');
            return;
        }

        $wholeChain = $groupId <= 0;
        if (!$wholeChain) {
            $chainId = (int) MissingWalletStop::chainOf($check, $groupId);
            if ($chainId <= 0) {
                \WP_CLI::error("Community {$groupId} is not one of the {$check} check.");
                return;
            }
        }

        // Shown and asked WITHOUT the lock: a check that finds it held skips
        // its whole run, and nobody knows how long the answer takes.
        $shown = $this->withoutWallet($check, $chainId, $groupId);
        if ($shown === []) {
            \WP_CLI::success('Every member has a wallet. Nothing to allow.');
            return;
        }
        $this->show($check, $chainId, $wholeChain, $shown);
        \WP_CLI::confirm('Is this right, and may the check remove them?');

        if (!AdvisoryLock::acquire(MissingWalletStop::LOCKS[$check], self::LOCK_WAIT)) {
            \WP_CLI::error('A check is running. Nothing was changed; please try again in a minute.');
            return;
        }
        try {
            $still   = $this->withoutWallet($check, $chainId, $groupId);
            $allowed = [];
            foreach ($shown as $id => $userIds) {
                $both = array_values(array_intersect($userIds, $still[$id] ?? []));
                if ($both !== []) {
                    $allowed[$id] = $both;
                }
            }
            $until = $allowed === [] ? 0 : MissingWalletStop::allow($check, $allowed);
        } finally {
            AdvisoryLock::release(MissingWalletStop::LOCKS[$check]);
        }
        if ($allowed === []) {
            \WP_CLI::success('They all have a wallet by now. Nothing to allow.');
            return;
        }
        if ($until === null) {
            \WP_CLI::error('The permission could not be stored. Please try again.');
            return;
        }

        $people = count(array_unique(array_merge(...array_values($allowed))));
        AuditLogger::log('community_wallet_stop_allowed', $wholeChain ? $chainId : $groupId, [
            'check'       => $check,
            'communities' => count($allowed),
            'members'     => $people,
            'approver'    => $approver,
            'via'         => 'cli',
        ], $wholeChain ? 'chain' : 'group');
        \WP_CLI::success(sprintf('%d members may be removed until %s.', $people, gmdate('c', $until)));
    }

    /**
     * Everybody the yes would cover, and out of how many: a fault in our own
     * data shows here, as nearly everybody.
     *
     * @param array<int, list<int>> $shown
     */
    private function show(string $check, int $chainId, bool $wholeChain, array $shown): void
    {
        try {
            if ($wholeChain) {
                \WP_CLI::log(sprintf(
                    'Chain %d: %d of %d people in its communities have no wallet there.',
                    $chainId,
                    count(array_unique(array_merge(...array_values($shown)))),
                    WalletRepository::countRemovablePeopleByChainOrThrow($check)['chains'][$chainId] ?? 0
                ));
            }
            foreach ($shown as $id => $userIds) {
                \WP_CLI::log(sprintf(
                    'Community %d: %d of %d members have no wallet on its chain. Member ids: %s',
                    $id,
                    count($userIds),
                    WalletRepository::countRemovableMembersOrThrow($id),
                    implode(', ', $userIds)
                ));
            }
        } catch (RepositoryReadFailure) {
            \WP_CLI::error('The members could not be read. Nothing was changed.');
        }
    }

    /**
     * @param MissingWalletStop::HOLDERS|MissingWalletStop::DELEGATORS $check
     * @return array<int, list<int>> community => its members without a wallet
     */
    private function withoutWallet(string $check, int $chainId, int $groupId): array
    {
        try {
            if ($groupId > 0) {
                $userIds = MissingWalletStop::withoutWalletOrThrow($groupId, $chainId);

                return $userIds === [] ? [] : [$groupId => $userIds];
            }
            $rows = MissingWalletStop::withoutWalletEverywhereOrThrow($check, [$chainId]);
        } catch (RepositoryReadFailure) {
            \WP_CLI::error('The members could not be read. Nothing was changed.');
            return [];
        }
        if (count($rows) > WalletRepository::MEMBERS_WITHOUT_WALLET_MAX) {
            \WP_CLI::error(sprintf('More than %d have no wallet on this chain. Nothing was changed: look at the wallet table first.', WalletRepository::MEMBERS_WITHOUT_WALLET_MAX));
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[$row['group_id']][] = $row['user_id'];
        }

        return $out;
    }
}
