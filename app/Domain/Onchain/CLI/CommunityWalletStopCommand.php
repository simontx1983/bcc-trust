<?php
/**
 * `wp bcc-trust community-wallet-stop` — see which communities a check has
 * stopped because unusually many members have no wallet on their chain, and
 * let those members go after somebody has looked.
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
use BCC\Trust\Onchain\Services\MissingWalletStop;

if (!defined('ABSPATH')) {
    exit;
}

final class CommunityWalletStopCommand
{
    /** Seconds to wait for a check that is running. */
    private const LOCK_WAIT = 30;

    /**
     * List the stopped communities.
     *
     * @subcommand list
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function list_(array $args, array $assoc): void
    {
        $rows = MissingWalletStop::stoppedCommunities();
        if ($rows === []) {
            \WP_CLI::success('No community is stopped.');
            return;
        }
        foreach ($rows as $row) {
            \WP_CLI::log(sprintf(
                'Community %d (%s): %d of %d members have no wallet, stopped since %s, %d allowed to go.',
                $row['group_id'],
                $row['check'],
                $row['without_wallet'],
                $row['members'],
                $row['stopped_since'],
                $row['allowed']
            ));
        }
    }

    /**
     * Let the members without a wallet be removed from one community.
     *
     * Shows them and asks. The next regular checks then remove those who
     * still have no wallet. Anybody else is not covered. Lasts 7 days.
     *
     * ## OPTIONS
     *
     * <community_id>
     * : The community.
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
        $check    = (string) ($assoc['check'] ?? '');
        $approver = trim((string) ($assoc['approver'] ?? ''));
        if ($groupId <= 0 || !in_array($check, [MissingWalletStop::HOLDERS, MissingWalletStop::DELEGATORS], true) || $approver === '') {
            \WP_CLI::error('Usage: wp bcc-trust community-wallet-stop allow <community_id> --check=<holders|delegators> --approver=<name>');
            return;
        }

        $chainId = MissingWalletStop::chainOf($check, $groupId);
        if ($chainId === null) {
            \WP_CLI::error("Community {$groupId} is not one of the {$check} check.");
            return;
        }

        // Shown and asked WITHOUT the lock: a check that finds it held skips
        // its whole run, and nobody knows how long the answer takes.
        $shown = $this->withoutWallet($groupId, $chainId);
        if ($shown === []) {
            \WP_CLI::success('Every member has a wallet. Nothing to allow.');
            return;
        }
        \WP_CLI::log('Members without a wallet on the community\'s chain: ' . count($shown));
        \WP_CLI::log('Member ids: ' . implode(', ', $shown));
        \WP_CLI::confirm('Is this right, and may the check remove them?');

        if (!AdvisoryLock::acquire(MissingWalletStop::LOCKS[$check], self::LOCK_WAIT)) {
            \WP_CLI::error('A check is running. Nothing was changed; please try again in a minute.');
            return;
        }
        try {
            $allowed = array_values(array_intersect($shown, $this->withoutWallet($groupId, $chainId)));
            $until   = $allowed === [] ? 0 : MissingWalletStop::allow($check, $groupId, $allowed);
        } finally {
            AdvisoryLock::release(MissingWalletStop::LOCKS[$check]);
        }
        if ($allowed === []) {
            \WP_CLI::success('They all have a wallet by now. Nothing to allow.');
            return;
        }

        AuditLogger::log('community_wallet_stop_allowed', $groupId, [
            'check'    => $check,
            'members'  => count($allowed),
            'approver' => $approver,
            'via'      => 'cli',
        ], 'group');
        \WP_CLI::success(sprintf('%d members may be removed until %s.', count($allowed), gmdate('c', $until)));
    }

    /** @return list<int> */
    private function withoutWallet(int $groupId, int $chainId): array
    {
        try {
            return MissingWalletStop::withoutWalletOrThrow($groupId, $chainId);
        } catch (RepositoryReadFailure) {
            \WP_CLI::error('The members could not be read. Nothing was changed.');
            return [];
        }
    }
}
