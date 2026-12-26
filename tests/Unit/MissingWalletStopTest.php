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
    private function community(int $members, int $without, int $groupId = self::GROUP, int $from = 1001, int $chain = self::CHAIN): array
    {
        \BccRevokeWorld::$gateConfigs[$groupId] = new GatedGroupConfig($groupId, $chain, 'SYMBOL', 1, 55);
        $ids = range($from, $from + $members - 1);
        \BccRevokeWorld::$members[$groupId] = [(object) ['user_id' => self::OWNER, 'role' => 'member_owner']];
        foreach ($ids as $i => $user) {
            \BccRevokeWorld::$members[$groupId][] = (object) ['user_id' => $user, 'role' => 'member'];
            unset(\BccRevokeWorld::$wallets[$user]);
            if ($i >= $without) {
                self::link($user, chain: $chain);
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

    private static function link(int $user, string $prefix = 'cosmos', int $chain = self::CHAIN): void
    {
        \BccRevokeWorld::linkWallet($user, $user, $chain, $prefix . '1' . str_pad((string) $user, 38, 'q', STR_PAD_LEFT));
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
        return array_values(array_filter(array_column(MissingWalletStop::stopped(), 'group_id')));
    }

    /** @return array<string, mixed> its entry */
    private static function stoppedCommunity(int $groupId = self::GROUP): array
    {
        $entries = array_values(array_filter(MissingWalletStop::stopped(), static fn (array $e): bool => $e['group_id'] === $groupId));
        self::assertCount(1, $entries);

        return $entries[0];
    }

    /** @return list<string> the levels it was logged for */
    private static function loggedStops(): array
    {
        $lines = array_filter(Logger::$lines, static fn (array $l): bool => str_contains($l['message'], 'community check stopped'));

        return array_values(array_map(static fn (array $l): string => $l['context']['stopped'], $lines));
    }

    /** Ten communities of four, each with members of its own, and nobody has a wallet. */
    private function tenSmallOnes(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->community(4, 4, self::GROUP + $i, 2001 + 4 * $i);
        }
    }

    /**
     * @param array<string, string> $assoc
     * @return string|null why it ended early
     */
    private function cli(string $command, array $assoc = ['check' => 'holders', 'approver' => 'Phillip'], ?int $groupId = self::GROUP): ?string
    {
        \WP_CLI::$out = [];
        try {
            (new CommunityWalletStopCommand())->{$command}($groupId === null ? [] : [(string) $groupId], $assoc);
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
            self::assertSame([], MissingWalletStop::stopped());
            self::assertSame(array_fill(0, $without, 'no_wallet_on_chain'), array_column(array_column(\BccRevokeWorld::$audit, 'meta'), 'reason'));
            return;
        }

        self::assertSame($ids, $this->stillIn());
        self::assertSame(0, $stats['revoked']);
        self::assertSame($without, $stats['held_no_wallet']);
        self::assertSame([], \BccRevokeWorld::$audit);
        $entry = self::stoppedCommunity();
        self::assertSame(['holders', self::GROUP, $members, $without, 0], [$entry['check'], $entry['group_id'], $entry['members'], $entry['without_wallet'], $entry['allowed']]);
        self::assertSame(['community', 'chain', 'everything'], self::loggedStops(), 'it is all there is, so it is too many at every level');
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
        self::assertSame(19, MissingWalletStop::stopped()[0]['members']);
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
        self::assertSame([], MissingWalletStop::stopped(), 'nothing is known about it');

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

    // ── a chain, and everything ─────────────────────────────────────────

    /** Four of four is never too many by itself. Ten times four is. */
    public function testManySmallCommunitiesTogetherAreTooMany(): void
    {
        $this->tenSmallOnes();

        $stats = $this->sweep();

        self::assertSame([0, 40], [$stats['revoked'], $stats['held_no_wallet']]);
        self::assertSame([['chain', null, self::CHAIN, 40, 40, null], ['everything', null, null, 40, 40, null]], self::levels());
        self::assertSame(['chain', 'everything'], self::loggedStops(), 'not once per community');
        self::assertSame(1, \BccRevokeWorld::$wideReads, 'read once per run');
        self::assertSame('stopped', $this->recheck(2001));

        // The wallets are back, and nobody asks about anybody any more.
        for ($user = 2001; $user <= 2040; $user++) {
            self::link($user);
        }
        $this->sweep();
        self::assertSame([], MissingWalletStop::stopped());
    }

    /** @return list<array{string, int|null, int|null, int, int|string, int|null}> chains first */
    private static function levels(): array
    {
        $rows = array_map(
            static fn (array $e): array => [$e['stopped'], $e['group_id'], $e['chain_id'], $e['members'], $e['without_wallet'], $e['allowed']],
            MissingWalletStop::stopped()
        );
        sort($rows);

        return $rows;
    }

    public function testOneBrokenChainDoesNotHoldBackTheOthers(): void
    {
        \BccRevokeWorld::seedChain(9, 'osmosis', 'cosmos');
        $broken = [...$this->community(4, 4, 7001, 2001), ...$this->community(4, 4, 7002, 2011)];
        $fine   = $this->community(100, 1, 7003, 3001, 9);

        self::assertSame(1, $this->sweep()['revoked']);

        self::assertSame($broken, [...$this->stillIn(7001), ...$this->stillIn(7002)]);
        self::assertSame(array_slice($fine, 1), $this->stillIn(7003));
        self::assertSame([['chain', null, self::CHAIN, 8, 8, null]], self::levels());
    }

    /** 25 of 400 is not too many on either chain, and 50 altogether is. */
    public function testManySpreadOverSeveralChainsAreTooMany(): void
    {
        \BccRevokeWorld::seedChain(9, 'osmosis', 'cosmos');
        $this->community(400, 25, 7001, 2001);
        $this->community(400, 25, 7002, 3001, 9);

        self::assertSame(0, $this->sweep()['revoked']);
        self::assertSame([['everything', null, null, 800, 50, null]], self::levels());
    }

    public function testSomebodyInFiveCommunitiesIsOnePerson(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->community(4, 2, self::GROUP + $i);
        }

        self::assertSame(10, $this->sweep()['revoked'], 'ten memberships, but two people');
        self::assertSame([], MissingWalletStop::stopped());
    }

    public function testWhoLosesTheirWalletAfterTheWideCountIsNotCovered(): void
    {
        $this->community(20, 1);
        $small = $this->community(4, 0, self::GROUP + 1, 2001);
        $stop  = new MissingWalletStop(MissingWalletStop::HOLDERS);
        self::assertTrue($stop->mayRemove(1001, self::GROUP, self::CHAIN));

        self::unlink($small);

        self::assertFalse($stop->mayRemove($small[0], self::GROUP + 1, self::CHAIN), 'four of four alone would pass');
    }

    public function testWithoutTheWideCountNobodyGoesNotEvenWithAPermission(): void
    {
        $ids = $this->community(20, 6);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');
        self::unlink([$ids[10]]);
        $this->community(4, 1, self::GROUP + 1, 2001);
        \BccRevokeWorld::$failWideCount = true;

        $stats = $this->sweep();

        self::assertSame([0, 1], [$stats['revoked'], $stats['wallet_counts_failed']], 'tried once, not once per community');
        self::assertContains('chain', array_column(MissingWalletStop::stopped(), 'stopped'), 'nothing new is known');

        \BccRevokeWorld::$failWideCount = false;
        self::assertSame(8, $this->sweep()['revoked']);
    }

    /** The list is cut off, so no chain can be judged by it, and staff see that it is not a count. */
    public function testMoreThanTheListHoldsStopsEverything(): void
    {
        $this->community(30000, 5001);
        $this->community(4, 1, self::GROUP + 1, 50001);
        $stop = new MissingWalletStop(MissingWalletStop::HOLDERS);

        self::assertFalse($stop->mayRemove(50001, self::GROUP + 1, self::CHAIN));

        self::assertSame([['everything', null, null, 30004, 'more than 5000 (the list ends there)', null]], self::levels());
        $this->cli('list_');
        self::assertStringStartsWith('All communities (holders): more than 5000 (the list ends there) of 30004 members have no wallet, stopped since ', \WP_CLI::$out[0]);
        self::assertTrue(end(Logger::$lines)['context']['more']);
        self::assertStringContainsString('More than 5000 have no wallet on this chain', (string) $this->cli('allow', ['chain' => '8', 'check' => 'holders', 'approver' => 'Phillip'], null));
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
        self::assertSame(['held_no_wallet' => 1, 'wallet_counts_failed' => 0], $stop->finish());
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
        \BccRevokeWorld::$options[self::OPTION]['chains'][self::CHAIN]['since']  = 1000;
        \BccRevokeWorld::$options[self::OPTION]['all']['since']                  = 1000;

        $this->sweep();

        self::assertSame(array_fill(0, 3, gmdate('c', 1000)), array_column(MissingWalletStop::stopped(), 'stopped_since'));
        self::assertSame(['community', 'chain', 'everything'], self::loggedStops());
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

        self::assertSame([], MissingWalletStop::stopped());
        self::assertSame([], \BccRevokeWorld::$options[self::OPTION]['stopped']);
        self::assertSame($ids, $this->stillIn());
    }

    public function testADeletedOrUngatedCommunityIsNotListed(): void
    {
        $this->community(20, 6);
        $this->sweep();

        \BccRevokeWorld::$notPublished = null;
        self::assertSame([self::GROUP], $this->stoppedIds(), 'unreadable: listed');
        \BccRevokeWorld::$notPublished = [self::GROUP => true];
        self::assertSame([], $this->stoppedIds());
        \BccRevokeWorld::$notPublished = [];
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

        self::assertSame('Community 7001: 6 of 20 members have no wallet on its chain. Member ids: 1001, 1002, 1003, 1004, 1005, 1006', \WP_CLI::$out[0]);
        self::assertSame(['acquire:' . NftGroupRevokeService::SWEEP_LOCK, 'release:' . NftGroupRevokeService::SWEEP_LOCK], AdvisoryLock::$calls);
        self::assertSame([1002, 1003, 1004, 1005, 1006], \BccRevokeWorld::$options[self::OPTION]['allowed'][self::GROUP]['ids']);
        self::assertSame(5, self::stoppedCommunity()['allowed']);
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
        self::assertSame(6, self::stoppedCommunity()['without_wallet'], 'counted without those who may go');
    }

    /** The named are out of both numbers: 5 of the other 10, not 5 of 20. */
    public function testThePermittedDoNotMakeTheOthersLookFew(): void
    {
        $ids = $this->community(20, 10);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');
        self::unlink(array_slice($ids, 10, 5));

        self::assertSame(10, $this->sweep()['revoked']);

        self::assertSame(array_slice($ids, 10), $this->stillIn());
        self::assertSame([10, 5], [self::stoppedCommunity()['members'], self::stoppedCommunity()['without_wallet']]);
    }

    /**
     * Five people have a permission in the big community, but none for the
     * two small ones they are also in. They count on both sides there.
     */
    #[DataProvider('chainSizes')]
    public function testAPermissionForOneCommunityDoesNotCoverAnother(int $people, bool $stopped): void
    {
        $this->community(3, 3, 6001, 1001);
        $this->community(2, 2, 6002, 1004);
        $this->community($people, 6);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');

        self::assertSame($stopped ? 6 : 11, $this->sweep()['revoked']);
        self::assertSame($stopped ? [1001, 1002, 1003] : [], $this->stillIn(6001));
    }

    /** @return iterable<string, array{int, bool}> the sixth is out of the total, the five are not */
    public static function chainSizes(): iterable
    {
        yield '5 of 19' => [20, true];
        yield '5 of 21' => [22, false];
    }

    public function testAWholeChainCanBeAllowed(): void
    {
        $this->tenSmallOnes();
        $late = $this->community(20, 0, 7100, 3001);
        $this->sweep();
        AdvisoryLock::reset();
        \WP_CLI::$onConfirm = static function (): void { self::link(2001); };

        self::assertNull($this->cli('allow', ['chain' => '8', 'check' => 'holders', 'approver' => 'Phillip'], null));

        self::assertSame('Chain 8: 40 of 60 people in its communities have no wallet there.', \WP_CLI::$out[0]);
        self::assertSame('Community 7001: 4 of 4 members have no wallet on its chain. Member ids: 2001, 2002, 2003, 2004', \WP_CLI::$out[1]);
        self::assertStringStartsWith('Success: 39 members may be removed until ', end(\WP_CLI::$out));
        self::assertSame([8, 'chain', 39, 10], [
            \BccRevokeWorld::$audit[0]['target_id'], \BccRevokeWorld::$audit[0]['target_type'],
            \BccRevokeWorld::$audit[0]['meta']['members'], \BccRevokeWorld::$audit[0]['meta']['communities'],
        ]);

        // Six others on that chain lose theirs: they were not shown.
        self::unlink(array_slice($late, 0, 6));
        self::assertSame(39, $this->sweep()['revoked']);
        self::assertSame($late, $this->stillIn(7100));
        self::assertSame([2001], $this->stillIn(7001));
    }

    public function testAPermissionKeepsItsEndAndGoesWithItsLastMember(): void
    {
        $ids = $this->community(20, 6);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');
        $until = time() + 1000;
        \BccRevokeWorld::$options[self::OPTION]['allowed'][self::GROUP]['until'] = $until;
        \BccRevokeWorld::$refusedLeaves = $ids;
        self::link($ids[0]);

        $this->sweep();
        self::assertSame(['ids' => array_slice($ids, 1, 5), 'until' => $until], \BccRevokeWorld::$options[self::OPTION]['allowed'][self::GROUP]);
        self::assertSame([], MissingWalletStop::stopped(), 'only permitted people are left');

        array_map(self::link(...), array_slice($ids, 1, 5));
        $this->sweep(); // meets nobody without a wallet
        self::assertSame([], \BccRevokeWorld::$options[self::OPTION]['allowed']);
    }

    /** The check's process read the option before the yes was given. */
    public function testAYesGivenSinceTheOptionWasLastReadIsNotLost(): void
    {
        $this->community(20, 6);
        $this->sweep();
        $old = \BccRevokeWorld::$options[self::OPTION];
        \WP_CLI::$onConfirm = static function (): void {};
        $this->cli('allow');
        \BccRevokeWorld::$cachedOptions[self::OPTION] = $old;

        self::assertSame(6, $this->sweep()['revoked']);
    }

    public function testAYesThatWasNotStoredIsNotReportedAsOne(): void
    {
        $this->community(20, 6);
        $this->sweep();
        \WP_CLI::$onConfirm = static function (): void {};
        \BccRevokeWorld::$failOptionWrite = true;

        self::assertSame('The permission could not be stored. Please try again.', $this->cli('allow'));
        self::assertSame([], \BccRevokeWorld::$audit);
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

        self::assertSame(0, self::stoppedCommunity()['allowed']);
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
        self::assertStringStartsWith('Usage:', (string) $this->cli('allow', groupId: null));
        self::assertStringStartsWith('Usage:', (string) $this->cli('allow', ['chain' => '8', 'check' => 'holders', 'approver' => 'Phillip']), 'one or the other');
        self::assertStringStartsWith('Usage:', (string) $this->cli('allow', ['chain' => 'all', 'check' => 'holders', 'approver' => 'Phillip'], null));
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
        self::assertSame(['Success: Nothing is stopped.'], \WP_CLI::$out);

        $this->community(20, 6);
        $this->sweep();

        $health = MissingWalletStop::addHealth(['other' => 1]);
        self::assertSame(1, $health['other']);
        self::assertSame(
            ['check' => 'holders', 'stopped' => 'community', 'group_id' => self::GROUP, 'chain_id' => self::CHAIN, 'members' => 20, 'without_wallet' => 6],
            array_slice($health['communities_stopped_missing_wallets'][2], 0, 6)
        );
        [$kept, $item] = MissingWalletStop::addNotification([['id' => 'x']]);
        self::assertSame(['id' => 'x'], $kept);
        self::assertSame(['id', 'source', 'level', 'message'], array_keys($item));
        self::assertStringNotContainsString('7001', $item['message']);

        $this->cli('list_');
        self::assertStringStartsWith('Community 7001 (holders): 6 of 20 members have no wallet, stopped since ', \WP_CLI::$out[2]);
    }
}
