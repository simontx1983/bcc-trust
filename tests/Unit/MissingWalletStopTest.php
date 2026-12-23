<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Trust\Onchain\CLI\CommunityWalletStopCommand;
use BCC\Trust\Onchain\Services\MissingWalletStop;
use BCC\Trust\Onchain\Services\NftGroupRevokeService;
use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
use BCC\Trust\Onchain\ValueObjects\GateIdentity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Many members at once without a wallet: the holder check stops and asks.
 *
 * Every test runs the REAL sweep, one-member check and command; only the
 * tables, PeepSo and WP-CLI are doubles. The two queries themselves are
 * proven on MariaDB in NftRevocationFailSafeIntegrationTest, the delegator
 * check in ValidatorRevokeSweepPlaceTest.
 */
#[CoversClass(MissingWalletStop::class)]
#[CoversClass(CommunityWalletStopCommand::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MissingWalletStopTest extends TestCase
{
    private const GROUP    = 7001;
    private const OWNER    = 900;
    private const CHAIN    = 8;
    private const CONTRACT = 'cosmos12gsv9tmjhhg86wg9fnd9cnju28jx3fxva9cn8dh9meketkfxxajqmg3exz';
    private const OPTION   = 'bcc_trust_missing_wallet_stop_holders';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/community-wallet-stop-stubs.php';
        \BccRevokeWorld::reset();
        Logger::reset();
        AdvisoryLock::reset();
        \BccRevokeWorld::seedChain(self::CHAIN, 'cosmos', 'cosmos');
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 1000;
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /**
     * A community whose collection can't be resolved: nobody asks a provider,
     * and only members without a wallet can go. The owner has none either.
     *
     * @return list<int> the members, 1001 first; the first $without have no wallet
     */
    private function community(int $members, int $without, int $groupId = self::GROUP): array
    {
        \BccRevokeWorld::$gateConfigs[$groupId] = new GatedGroupConfig($groupId, self::CHAIN, 'SYMBOL', 1, 55);
        $ids = range(1001, 1000 + $members);
        \BccRevokeWorld::$members[$groupId] = [(object) ['user_id' => self::OWNER, 'role' => 'member_owner']];
        foreach ($ids as $i => $user) {
            \BccRevokeWorld::$members[$groupId][] = (object) ['user_id' => $user, 'role' => 'member'];
            unset(\BccRevokeWorld::$wallets[$user]);
            if ($i >= $without) {
                self::link($user);
            }
        }

        return $ids;
    }

    /** The same community with a collection that can be asked about; everybody with a wallet holds one. */
    private function resolved(): void
    {
        \BccRevokeWorld::$gateConfigs[self::GROUP] = new GatedGroupConfig(self::GROUP, self::CHAIN, self::CONTRACT, 1, 55);
        \BccRevokeWorld::$identities[self::GROUP]  = GateIdentity::resolved(self::CONTRACT, 'cosmos', 'cosmos', 55);
        foreach (\BccRevokeWorld::$wallets as $wallets) {
            \BccRevokeWorld::$answers[$wallets[0]->wallet_address . '|' . self::CONTRACT] = ['exact', 1];
        }
    }

    private static function link(int $user, string $prefix = 'cosmos'): void
    {
        \BccRevokeWorld::linkWallet($user, $user, self::CHAIN, $prefix . '1' . str_pad((string) $user, 38, 'q', STR_PAD_LEFT));
    }

    /** @param list<int> $users */
    private static function unlink(array $users): void
    {
        foreach ($users as $user) {
            unset(\BccRevokeWorld::$wallets[$user]);
        }
    }

    /** @return array<string, mixed> */
    private function sweep(): array
    {
        return (new NftGroupRevokeService())->sweep();
    }

    private function recheck(int $user): string
    {
        return (new NftGroupRevokeService())->recheckMember($user, self::GROUP);
    }

    /** @return list<int> the members who are in, without the owner */
    private function stillIn(int $groupId = self::GROUP): array
    {
        return array_values(array_diff(array_map(
            static fn (object $m): int => (int) $m->user_id,
            \BccRevokeWorld::$members[$groupId]
        ), [self::OWNER]));
    }

    /** @return list<int> */
    private function stoppedIds(): array
    {
        return array_column(MissingWalletStop::stoppedCommunities(), 'group_id');
    }

    /**
     * @param array<string, string> $assoc
     * @return string|null why it ended early
     */
    private function cli(string $command, array $assoc = ['check' => 'holders', 'approver' => 'Phillip'], int $groupId = self::GROUP): ?string
    {
        \WP_CLI::$out = [];
        try {
            (new CommunityWalletStopCommand())->{$command}([(string) $groupId], $assoc);
        } catch (\BccCliHalt $halt) {
            return $halt->getMessage();
        }

        return null;
    }

    // ── the limit ───────────────────────────────────────────────────────

    /** @return iterable<string, array{int, int, bool}> */
    public static function sizes(): iterable
    {
        yield 'all four of four: too few to tell'     => [4, 4, false];
        yield 'four of ten'                           => [10, 4, false];
        yield 'five of five'                          => [5, 5, true];
        yield 'five of twenty: a quarter, not more'   => [20, 5, false];
        yield 'six of twenty'                         => [20, 6, true];
        yield '49 of 400'                             => [400, 49, false];
        yield '50 of 400: many, whatever the share'   => [400, 50, true];
    }

    #[DataProvider('sizes')]
    public function testAboveTheLimitNobodyGoesAndBelowItEverybodyWithoutAWallet(int $members, int $without, bool $stopped): void
    {
        $ids = $this->community($members, $without);

        $stats = $this->sweep();

        if (!$stopped) {
            self::assertSame(array_slice($ids, $without), $this->stillIn());
            self::assertSame($without, $stats['revoked']);
            self::assertSame(0, $stats['held_no_wallet']);
            self::assertSame([], MissingWalletStop::stoppedCommunities());
            self::assertSame(array_fill(0, $without, 'no_wallet_on_chain'), array_column(array_column(\BccRevokeWorld::$audit, 'meta'), 'reason'));
            return;
        }

        self::assertSame($ids, $this->stillIn());
        self::assertSame(0, $stats['revoked']);
        self::assertSame($without, $stats['held_no_wallet']);
        self::assertSame([], \BccRevokeWorld::$audit);
        [$entry] = MissingWalletStop::stoppedCommunities();
        self::assertSame(['holders', self::GROUP, $members, $without, 0], [$entry['check'], $entry['group_id'], $entry['members'], $entry['without_wallet'], $entry['allowed']]);
        self::assertCount(1, array_filter(Logger::$lines, static fn (array $l): bool => str_contains($l['message'], 'community check stopped')));
    }

    public function testModeratorsAndManagersAreCountedAndWhoIsNotAMemberIsNot(): void
    {
        $ids = $this->community(20, 5);
        \BccRevokeWorld::$members[self::GROUP][1]->role = 'member_moderator';
        \BccRevokeWorld::$members[self::GROUP][2]->role = 'member_manager';
        \BccRevokeWorld::$members[self::GROUP][20]->role = 'banned';

        // 5 of 19: more than a quarter. As 5 of 20, or as 3 of anything, they would go.
        $this->sweep();

        self::assertSame($ids, $this->stillIn());
        self::assertSame(19, MissingWalletStop::stoppedCommunities()[0]['members']);
    }

    public function testACommunityThatCouldNotBeCountedLosesNobodyAndTheRunSaysSo(): void
    {
        $ids = $this->community(20, 2);
        \BccRevokeWorld::$failWalletCount = true;

        $stats = $this->sweep();

        self::assertSame($ids, $this->stillIn());
        self::assertSame(1, $stats['wallet_counts_failed']);
        self::assertSame(2, $stats['held_no_wallet']);
        self::assertSame('stopped', $this->recheck($ids[0]));
        self::assertSame([], MissingWalletStop::stoppedCommunities(), 'nothing is known about it');

        \BccRevokeWorld::$failWalletCount = false;
        self::assertSame(2, $this->sweep()['revoked']);
    }

    /** Every other reason goes on in a stopped community. */
    public function testWhoSoldTheirNftStillGoesFromAStoppedCommunity(): void
    {
        $ids = $this->community(20, 6);
        $this->resolved();
        $seller = $ids[10];
        \BccRevokeWorld::$answers[\BccRevokeWorld::$wallets[$seller][0]->wallet_address . '|' . self::CONTRACT] = ['exact', 0];

        $stats = $this->sweep();

        self::assertSame(array_values(array_diff($ids, [$seller])), $this->stillIn());
        self::assertSame(1, $stats['revoked']);
        self::assertSame('reverification_ineligible', \BccRevokeWorld::$audit[0]['meta']['reason']);
        self::assertSame([self::GROUP], $this->stoppedIds());
    }

    /** A changed chain prefix makes every wallet foreign at once. */
    public function testWalletsInAnotherChainsFormCountAsNone(): void
    {
        $ids = $this->community(20, 0);
        self::unlink(array_slice($ids, 0, 6));
        foreach (array_slice($ids, 0, 6) as $user) {
            self::link($user, 'osmo');
        }
        $this->resolved();

        $stats = $this->sweep();
        self::assertSame($ids, $this->stillIn());
        self::assertSame(6, $stats['held_no_wallet']);
        self::assertSame('stopped', $this->recheck($ids[0]));

        // Below the limit they go, as before.
        self::unlink([$ids[5]]);
        self::link($ids[5]);
        $this->resolved();
        self::assertSame(5, $this->sweep()['revoked']);
        self::assertSame('no_wallet_on_chain', \BccRevokeWorld::$audit[0]['meta']['reason']);
    }

    // ── one run, and the next ───────────────────────────────────────────

    public function testWhoLosesTheirWalletAfterTheCountIsNotCovered(): void
    {
        $ids  = $this->community(20, 2);
        $stop = new MissingWalletStop(MissingWalletStop::HOLDERS);
        self::assertTrue($stop->mayRemove($ids[0], self::GROUP, self::CHAIN));

        self::unlink($ids); // the table breaks half-way through

        self::assertTrue($stop->mayRemove($ids[1], self::GROUP, self::CHAIN));
        self::assertFalse($stop->mayRemove($ids[2], self::GROUP, self::CHAIN));
        self::assertSame(['held_no_wallet' => 1, 'wallet_counts_failed' => 0], $stop->stats());
    }

    public function testARunThatWasCutOffIsCountedAgain(): void
    {
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 2;
        $ids = $this->community(20, 3);

        $first = $this->sweep();
        self::assertTrue($first['stopped_early']);
        self::assertGreaterThan(0, $first['revoked']);
        $left = $this->stillIn();

        self::unlink(array_slice($ids, 10, 8));
        for ($i = 0; $i < 12; $i++) {
            self::assertSame(0, $this->sweep()['revoked']);
        }
        self::assertSame($left, $this->stillIn());
        self::assertSame([self::GROUP], $this->stoppedIds());
    }

    public function testASecondRunKeepsItStoppedAndSaysItOnce(): void
    {
        $this->community(20, 6);
        $this->sweep();
        \BccRevokeWorld::$options[self::OPTION]['stopped'][self::GROUP]['since'] = 1000;

        $this->sweep();

        self::assertSame(gmdate('c', 1000), MissingWalletStop::stoppedCommunities()[0]['stopped_since']);
        self::assertCount(1, array_filter(Logger::$lines, static fn (array $l): bool => str_contains($l['message'], 'community check stopped')));
    }

    public function testACommunityLeavesTheListByItselfOnceTheWalletsAreBack(): void
    {
        $ids = $this->community(20, 6);
        $this->sweep();
        foreach (array_slice($ids, 0, 6) as $user) {
            self::link($user);
        }

        // Nobody without a wallet is met any more, so nobody asks.
        self::assertSame(0, $this->sweep()['held_no_wallet']);

        self::assertSame([], MissingWalletStop::stoppedCommunities());
        self::assertSame([], \BccRevokeWorld::$options[self::OPTION]['stopped']);
        self::assertSame($ids, $this->stillIn());
    }

    public function testADeletedOrUngatedCommunityIsNotListed(): void
    {
        $this->community(20, 6);
        $this->sweep();

        \BccRevokeWorld::$goneGroups = null;
        self::assertSame([self::GROUP], $this->stoppedIds(), 'unreadable: listed');
        \BccRevokeWorld::$goneGroups = [self::GROUP];
        self::assertSame([], $this->stoppedIds());
        \BccRevokeWorld::$goneGroups = [];
        self::assertSame([self::GROUP], $this->stoppedIds());
        \BccRevokeWorld::$gateConfigs = [];
        self::assertSame([], $this->stoppedIds());
    }

    public function testAPageOfAStoppedCommunityStillCostsTheRunOne(): void
    {
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 2;
        $this->community(20, 6);
        $this->community(20, 6, self::GROUP + 1);

        $stats = $this->sweep();

        self::assertTrue($stats['stopped_early']);
        self::assertSame(0, $stats['checked']);
        self::assertSame([self::GROUP], $this->stoppedIds(), 'the second one is for the next run');
    }

    /** @return iterable<string, array{bool}> */
    public static function waysToBeGone(): iterable
    {
        yield 'left' => [false];
        yield 'banned' => [true];
    }

    // ── a removal that did not happen ───────────────────────────────────

    public function testARemovalPeepSoRefusedIsNotCountedAndTheMemberStays(): void
    {
        $ids = $this->community(20, 2);
        \BccRevokeWorld::$refusedLeaves = [$ids[0]];

        $stats = $this->sweep();

        self::assertSame(1, $stats['revoked']);
        self::assertSame([1002], array_map(static fn (array $a): int => $a['user_id'], \BccRevokeWorld::$audit));
        self::assertContains($ids[0], $this->stillIn());
    }

    /** PeepSo's leave() also says yes when there was nobody to remove. */
    #[DataProvider('waysToBeGone')]
    public function testWhoIsGoneInTheMeantimeIsNotAuditedAsRemoved(bool $banned): void
    {
        [$user] = $this->community(20, 1);
        $reads  = 0;
        \BccRevokeWorld::$onWalletPageRead = static function () use (&$reads, $user, $banned): void {
            if (++$reads !== 2) { // 1: the page. 2: they are looked at once more
                return;
            }
            foreach (\BccRevokeWorld::$members[self::GROUP] as $i => $row) {
                if ((int) $row->user_id !== $user) {
                    continue;
                }
                if ($banned) {
                    $row->role = 'banned';
                } else {
                    array_splice(\BccRevokeWorld::$members[self::GROUP], $i, 1);
                }
                return;
            }
        };

        self::assertSame(0, $this->sweep()['revoked']);
        self::assertSame([], \BccRevokeWorld::$audit);
        self::assertSame([], \BccRevokeWorld::$leaves, 'and nobody asked PeepSo to');
    }

    public function testTheOneMemberCheckKnowsTheLimitAndIsAuditedAsItself(): void
    {
        $ids = $this->community(20, 6);

        self::assertSame('stopped', $this->recheck($ids[0]));
        self::assertSame([self::GROUP], $this->stoppedIds());
        self::assertSame($ids, $this->stillIn());

        self::link($ids[5]);
        self::assertSame('revoked', $this->recheck($ids[0]));
        self::assertSame(['no_wallet_on_chain', 'holding_lost_recheck'], [\BccRevokeWorld::$audit[0]['meta']['reason'], \BccRevokeWorld::$audit[0]['meta']['via']]);
        self::assertSame([], $this->stoppedIds());
    }

    // ── staff let them go ───────────────────────────────────────────────

    public function testWhoWasShownGoesAndTheLockIsFreeWhileTheQuestionIsOpen(): void
    {
        $ids = $this->community(20, 6);
        $this->sweep();
        AdvisoryLock::reset();
        \WP_CLI::$onConfirm = function () use ($ids): void {
            self::assertSame([], AdvisoryLock::$calls, 'a check would skip its whole run');
            self::link($ids[0]);              // has one again: no longer meant
            self::unlink([$ids[10]]);         // was not shown
        };

        self::assertNull($this->cli('allow'));

        self::assertContains('Member ids: 1001, 1002, 1003, 1004, 1005, 1006', \WP_CLI::$out);
        self::assertSame(['acquire:' . NftGroupRevokeService::SWEEP_LOCK, 'release:' . NftGroupRevokeService::SWEEP_LOCK], AdvisoryLock::$calls);
        self::assertSame([1002, 1003, 1004, 1005, 1006], \BccRevokeWorld::$options[self::OPTION]['allowed'][self::GROUP]['ids']);
        self::assertSame(5, MissingWalletStop::stoppedCommunities()[0]['allowed']);
        self::assertSame(['community_wallet_stop_allowed', self::GROUP, 5, 'Phillip'], [
            \BccRevokeWorld::$audit[0]['action'], \BccRevokeWorld::$audit[0]['target_id'],
            \BccRevokeWorld::$audit[0]['meta']['members'], \BccRevokeWorld::$audit[0]['meta']['approver'],
        ]);

        // 1011 is one of 20: far below the limit by itself.
        self::assertSame(6, $this->sweep()['revoked']);
        self::assertSame([], $this->stoppedIds());
    }

    public function testAPermissionDoesNotCoverOthersWhoLoseTheirWalletLater(): void
    {
        $ids = $this->community(20, 6);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');

        // As many as were shown, but other people.
        foreach (array_slice($ids, 0, 6) as $user) {
            self::link($user);
        }
        self::unlink(array_slice($ids, 10, 6));
        self::assertSame(0, $this->sweep()['revoked']);
        self::assertSame($ids, $this->stillIn());
        self::assertSame([], \BccRevokeWorld::$options[self::OPTION]['allowed'], 'nobody it named is left, so it is used up');

        // And it does not come back with them.
        self::unlink(array_slice($ids, 0, 6));
        self::assertSame(0, $this->sweep()['revoked']);
    }

    public function testWithTooManyOthersOnlyWhoWasNamedGoes(): void
    {
        $ids = $this->community(30, 6);
        \BccRevokeWorld::$members[self::GROUP] = array_slice(\BccRevokeWorld::$members[self::GROUP], 0, 21);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');
        self::unlink(array_slice($ids, 10, 6));

        $stats = $this->sweep();

        self::assertSame(6, $stats['revoked']);
        self::assertSame(6, $stats['held_no_wallet']);
        self::assertSame(array_slice($ids, 6, 14), $this->stillIn());
        self::assertSame(6, MissingWalletStop::stoppedCommunities()[0]['without_wallet'], 'counted without those who may go');
    }

    public function testAPermissionEnds(): void
    {
        $ids = $this->community(20, 6);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');
        $until = \BccRevokeWorld::$options[self::OPTION]['allowed'][self::GROUP]['until'];
        self::assertEqualsWithDelta(time() + 7 * 86400, $until, 5);

        \BccRevokeWorld::$options[self::OPTION]['allowed'][self::GROUP]['until'] = time();

        self::assertSame(0, MissingWalletStop::stoppedCommunities()[0]['allowed']);
        self::assertSame(0, $this->sweep()['revoked']);
        self::assertSame($ids, $this->stillIn());
    }

    public function testTheCommandChangesNothingWithoutAClearYes(): void
    {
        $ids = $this->community(20, 6);
        $this->sweep();
        $before = \BccRevokeWorld::$options;

        self::assertSame('no', $this->cli('allow'));

        \WP_CLI::$onConfirm = static function (): void {};
        AdvisoryLock::$heldElsewhere = [NftGroupRevokeService::SWEEP_LOCK];
        self::assertStringContainsString('A check is running', (string) $this->cli('allow'));
        AdvisoryLock::$heldElsewhere = [];

        foreach ([['check' => 'holders'], ['approver' => 'Phillip'], ['check' => 'both', 'approver' => 'Phillip'], ['check' => 'holders', 'approver' => ' ']] as $assoc) {
            self::assertStringStartsWith('Usage:', (string) $this->cli('allow', $assoc));
        }
        self::assertStringContainsString('is not one of the holders check', (string) $this->cli('allow', groupId: 4711));

        AdvisoryLock::reset();
        \BccRevokeWorld::$failWalletCount = true;
        self::assertStringContainsString('could not be read', (string) $this->cli('allow'));
        \BccRevokeWorld::$failWalletCount = false;
        // The second read, under the lock, fails: the lock is given back.
        \WP_CLI::$onConfirm = static function (): void { \BccRevokeWorld::$failWalletCount = true; };
        self::assertStringContainsString('could not be read', (string) $this->cli('allow'));
        self::assertSame('release:' . NftGroupRevokeService::SWEEP_LOCK, AdvisoryLock::$calls[1] ?? null);
        \BccRevokeWorld::$failWalletCount = false;

        self::assertSame($before, \BccRevokeWorld::$options);
        self::assertSame([], \BccRevokeWorld::$audit);

        // Everybody has one by the time of the yes.
        \WP_CLI::$onConfirm = static fn () => array_map(self::link(...), array_slice($ids, 0, 6));
        self::assertNull($this->cli('allow'));
        self::assertSame('Success: They all have a wallet by now. Nothing to allow.', end(\WP_CLI::$out));
        self::assertNull($this->cli('allow'));
        self::assertSame('Success: Every member has a wallet. Nothing to allow.', end(\WP_CLI::$out));
        self::assertSame($before, \BccRevokeWorld::$options);
    }

    // ── where staff see it ──────────────────────────────────────────────

    public function testStaffSeeIdsAndCountsOnly(): void
    {
        self::assertSame([], MissingWalletStop::addNotification([]));
        self::assertNull($this->cli('list_'));
        self::assertSame(['Success: No community is stopped.'], \WP_CLI::$out);

        $this->community(20, 6);
        $this->sweep();

        $health = MissingWalletStop::addHealth(['other' => 1]);
        self::assertSame(1, $health['other']);
        self::assertSame(
            ['check', 'group_id', 'members', 'without_wallet', 'stopped_since', 'allowed'],
            array_keys($health['communities_stopped_missing_wallets'][0])
        );
        [$kept, $item] = MissingWalletStop::addNotification([['id' => 'x']]);
        self::assertSame(['id' => 'x'], $kept);
        self::assertSame(['id', 'source', 'level', 'message'], array_keys($item));
        self::assertStringStartsWith('1 community has unusually many members', $item['message']);

        $this->cli('list_');
        self::assertStringStartsWith('Community 7001 (holders): 6 of 20 members have no wallet, stopped since ', \WP_CLI::$out[0]);
    }
}
