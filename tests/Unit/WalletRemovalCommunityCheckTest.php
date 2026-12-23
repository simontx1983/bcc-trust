<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Trust\Onchain\OnchainPlugin;
use BCC\Trust\Onchain\Services\NftGroupRevokeService;
use BCC\Trust\Onchain\Services\ValidatorGroupRevokeService;
use BCC\Trust\Onchain\Services\WalletRemovalCommunityCheck;
use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
use BCC\Trust\Onchain\ValueObjects\GateIdentity;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * After a member removed a wallet, their wallet communities on that chain are
 * checked within minutes, by the rules of the regular check.
 *
 * The member has two wallets on the chain and is in one community of each
 * kind. The tests remove wallets and then run what was booked.
 */
#[CoversClass(WalletRemovalCommunityCheck::class)]
#[CoversClass(NftGroupRevokeService::class)]
#[CoversClass(ValidatorGroupRevokeService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletRemovalCommunityCheckTest extends TestCase
{
    private const MEMBER     = 501;
    private const OWNER      = 900;
    private const HOLDERS    = 7001;
    private const DELEGATORS = 7002;
    private const CHAIN      = 8;
    private const OTHER      = 1;
    private const FIRST      = 71;
    private const SECOND     = 72;
    private const COLLECTION = 'cosmos12gsv9tmjhhg86wg9fnd9cnju28jx3fxva9cn8dh9meketkfxxajqmg3exz';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wallet-removal-community-check-stubs.php';
        require_once CoreSibling::require('src/Cron/AsyncDispatcher.php');
        \BccRevokeWorld::reset();
        \CommunityCheckWorld::reset();
        Logger::reset();
        AdvisoryLock::reset();
        \BccRevokeWorld::seedChain(self::CHAIN, 'cosmos', 'cosmos');
        \BccRevokeWorld::seedChain(self::OTHER, 'ethereum', 'evm');
        \BccRevokeWorld::$filters['bcc_gated_group_revoke_batch_size'] = 1000;

        $this->holders(self::HOLDERS, self::CHAIN);
        $this->delegators(self::DELEGATORS, self::CHAIN);
        foreach ([self::FIRST, self::SECOND] as $link) {
            $this->link($link, 1);
        }
    }

    // ── the world ───────────────────────────────────────────────────────

    private function holders(int $groupId, int $chainId): void
    {
        \BccRevokeWorld::$gateConfigs[$groupId] = new GatedGroupConfig($groupId, $chainId, self::COLLECTION, 1, 55);
        \BccRevokeWorld::$identities[$groupId]  = GateIdentity::resolved(self::COLLECTION, 'cosmos', 'cosmos', 55);
        $this->members($groupId, [self::MEMBER => 'member']);
    }

    private function delegators(int $groupId, int $chainId): void
    {
        \BccRevokeWorld::$delegatorChains[$groupId] = $chainId;
        $this->members($groupId, [self::MEMBER => 'member']);
    }

    /** @param array<int, string> $roles */
    private function members(int $groupId, array $roles): void
    {
        \BccRevokeWorld::$members[$groupId] = [];
        foreach ([self::OWNER => 'member_owner'] + $roles as $userId => $role) {
            \BccRevokeWorld::$members[$groupId][] = (object) ['user_id' => $userId, 'role' => $role];
        }
    }

    private static function address(int $link): string
    {
        return 'cosmos1' . str_pad((string) $link, 38, 'q', STR_PAD_LEFT);
    }

    /** A wallet with this many of the collection, and as much delegated. */
    private function link(int $link, int $holds): void
    {
        \BccRevokeWorld::linkWallet(self::MEMBER, $link, self::CHAIN, self::address($link));
        \BccRevokeWorld::$answers[self::address($link) . '|' . self::COLLECTION] = ['exact', $holds];
        \CommunityCheckWorld::$stakes[$link] = (float) $holds;
    }

    private function remove(int ...$links): void
    {
        \BccRevokeWorld::$wallets[self::MEMBER] = array_values(array_filter(
            \BccRevokeWorld::$wallets[self::MEMBER],
            static fn (object $wallet): bool => !in_array($wallet->id, $links, true)
        ));
    }

    private static function book(int $chainId = self::CHAIN): bool
    {
        return WalletRemovalCommunityCheck::bookFor(self::MEMBER, $chainId);
    }

    /** What is booked: [seconds from now, community, attempt]. @return list<array{int, int, int}> */
    private static function booked(): array
    {
        $out = [];
        foreach ($GLOBALS['__bcc_sched'] as [$at, $hook, $args]) {
            if ($hook === WalletRemovalCommunityCheck::HOOK) {
                self::assertSame(self::MEMBER, $args[0]);
                $out[] = [$at - time(), $args[1], $args[2]];
            }
        }

        return $out;
    }

    /** Run everything booked for the check, once. */
    private static function runBooked(): void
    {
        $due = array_filter($GLOBALS['__bcc_sched'], static fn (array $e): bool => $e[1] === WalletRemovalCommunityCheck::HOOK);
        $GLOBALS['__bcc_sched'] = array_values(array_diff_key($GLOBALS['__bcc_sched'], $due));
        foreach ($due as [, , $args]) {
            WalletRemovalCommunityCheck::run(...$args);
        }
    }

    /** @return list<int> the communities the member is in */
    private static function communities(): array
    {
        $in = [];
        foreach (\BccRevokeWorld::$members as $groupId => $rows) {
            foreach ($rows as $row) {
                if ($row->user_id === self::MEMBER) {
                    $in[] = $groupId;
                }
            }
        }

        return $in;
    }

    /** What the member's record says about removals: [action, community, reason, via]. @return list<list<mixed>> */
    private static function record(): array
    {
        // Only the delegator communities tell the member, as in the regular check.
        self::assertSame(
            array_values(array_filter(\BccRevokeWorld::$leaves, static fn (string $leave): bool => str_starts_with($leave, self::DELEGATORS . ':'))),
            \BccRevokeWorld::$notices,
            'one notice for each removal'
        );

        return array_map(
            static fn (array $row): array => [$row['action'], $row['target_id'], $row['meta']['reason'], $row['meta']['via']],
            \BccRevokeWorld::$audit
        );
    }

    private static function regularCheck(): void
    {
        OnchainPlugin::instance()->nftGroupRevokeService()->sweep();
        OnchainPlugin::instance()->validatorGroupRevokeService()->sweep();
    }

    // ── what is booked ──────────────────────────────────────────────────

    public function testEveryWalletCommunityOnThatChainIsBookedOnceAndNoOther(): void
    {
        $this->holders(7101, self::OTHER);
        $this->delegators(7102, self::OTHER);
        $this->members(7103, [self::MEMBER => 'member']);                    // needs no wallet
        $this->holders(7104, self::CHAIN);
        $this->members(7104, []);                                            // not in it
        $this->holders(7105, self::CHAIN);
        $this->members(7105, [self::MEMBER => 'banned']);

        self::assertTrue(self::book());
        self::assertSame([[60, self::HOLDERS, 0], [90, self::DELEGATORS, 0]], self::booked(), 'one after the other, within minutes');

        self::assertTrue(self::book(), 'the clean-up ran twice');
        self::assertCount(2, self::booked());
    }

    /** Another check, hours away, must not stand in for this one. */
    public function testACheckThatWaitsForItsSecondLookDoesNotReplaceIt(): void
    {
        $waiting = [time() + 21600, NftGroupRevokeService::RECHECK_HOOK, [self::MEMBER, self::HOLDERS]];
        $GLOBALS['__bcc_sched'] = [$waiting];

        self::book();

        self::assertCount(2, self::booked());
        self::assertSame($waiting, $GLOBALS['__bcc_sched'][0], 'and it stays where it is');
    }

    public function testAtMostTwoHundredCommunitiesAreLookedAt(): void
    {
        for ($i = 0; $i < 210; $i++) {
            $this->holders(8000 + $i, self::CHAIN);
        }

        self::assertTrue(self::book());
        self::assertCount(200, self::booked());
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        foreach (['account', 'memberships', 'holder communities', 'delegator communities'] as $what) {
            yield $what => [$what];
        }
    }

    private static function failToRead(string $what): void
    {
        match ($what) {
            'account'               => \CommunityCheckWorld::$goneAccounts = null,
            'memberships'           => \BccRevokeWorld::$failMembershipRead = true,
            'holder communities'    => \BccRevokeWorld::$failGateRead = true,
            'delegator communities' => \CommunityCheckWorld::$failDelegatorGates = true,
            'wallets'               => \BccRevokeWorld::$failWalletRead = true,
        };
    }

    /** The clean-up then tries this step again. */
    #[DataProvider('unreadable')]
    public function testCommunitiesThatCannotBeReadAreNotTakenForNone(string $what): void
    {
        self::failToRead($what);

        $answer = null;
        try {
            $answer = self::book();
        } catch (\RuntimeException) {
        }
        self::assertNull($answer, 'must not answer');
        self::assertSame([], self::booked());
    }

    public function testACheckWordPressDidNotTakeIsNotBooked(): void
    {
        \CommunityCheckWorld::$refuseEvents = true;
        self::assertFalse(self::book());

        \CommunityCheckWorld::$refuseEvents = false;
        self::assertTrue(self::book());
    }

    public function testAMemberWithoutSuchACommunityNeedsNothing(): void
    {
        self::assertTrue(self::book(self::OTHER));
        self::assertTrue(self::book(0), 'a clean-up stored without the chain');
        self::assertSame([], self::booked());
    }

    // ── who goes and who stays ──────────────────────────────────────────

    public function testWithoutAWalletOnTheChainTheMemberIsOutOfBothKinds(): void
    {
        self::book();
        $this->remove(self::FIRST, self::SECOND);
        // Nobody has to answer for this.
        \BccRevokeWorld::$answers = [];
        \CommunityCheckWorld::$chainDown = true;

        self::runBooked();

        self::assertSame([], self::communities());
        self::assertSame([
            ['holder_group_revoked', self::HOLDERS, 'no_wallet_on_chain', 'wallet_removed'],
            ['validator_group_revoked', self::DELEGATORS, 'no_wallet_on_chain', 'wallet_removed'],
        ], self::record());
        self::assertSame(0, \BccRevokeWorld::providerCalls());
        self::assertSame([], \CommunityCheckWorld::$chainAsked);
        self::assertSame([], self::booked());
    }

    public function testAnotherWalletThatQualifiesKeepsThePlaces(): void
    {
        self::book();
        $this->remove(self::FIRST);

        self::runBooked();

        self::assertSame([self::HOLDERS, self::DELEGATORS], self::communities());
        self::assertSame([], self::record());
        self::assertSame([], self::booked());
    }

    public function testAnotherWalletThatDoesNotQualifyDoesNot(): void
    {
        $this->remove(self::SECOND);
        $this->link(73, 0);
        self::regularCheck();
        self::assertSame([self::HOLDERS, self::DELEGATORS], self::communities(), 'control: the first wallet kept both');

        self::book();
        $this->remove(self::FIRST);
        self::runBooked();

        self::assertSame([], self::communities());
        self::assertSame(['reverification_ineligible', 'reverification_ineligible'], array_column(self::record(), 2));
    }

    public function testAWalletThatWasAddedAgainKeepsThePlaces(): void
    {
        self::book();
        $this->remove(self::FIRST, self::SECOND);
        $this->link(self::FIRST + 100, 1); // the same wallet gets a new link

        self::runBooked();

        self::assertSame([self::HOLDERS, self::DELEGATORS], self::communities());
        self::assertSame([], self::record());
    }

    /** @return iterable<string, array{bool}> */
    public static function lastWallets(): iterable
    {
        yield 'none is left'                               => [false];
        yield 'the one left has another chain\'s address' => [true];
    }

    /** A missing wallet is the member's own doing here, not a fault. */
    #[DataProvider('lastWallets')]
    public function testTheMemberGoesEvenWhereTheRegularCheckStoppedForTooMany(bool $foreign): void
    {
        foreach ([self::HOLDERS, self::DELEGATORS] as $groupId) {
            $this->members($groupId, [self::MEMBER => 'member'] + array_fill_keys(range(1001, 1040), 'member'));
        }
        self::book();
        $this->remove(self::FIRST, self::SECOND);
        if ($foreign) {
            \BccRevokeWorld::linkWallet(self::MEMBER, 91, self::CHAIN, 'osmo1' . str_repeat('q', 38));
        }

        OnchainPlugin::instance()->nftGroupRevokeService()->sweep();
        self::assertContains(self::HOLDERS, self::communities(), 'control: the regular check stopped');

        self::runBooked();
        self::assertSame([], self::communities());
        self::assertCount(41, \BccRevokeWorld::$members[self::HOLDERS], 'and nobody else went');
        self::assertCount(41, \BccRevokeWorld::$members[self::DELEGATORS]);
    }

    public function testACollectionThatCannotBeAskedAboutOnlyCostsAMemberWithoutAWallet(): void
    {
        \BccRevokeWorld::$identities = [];
        self::book();
        $this->remove(self::FIRST);
        self::runBooked();
        self::assertContains(self::HOLDERS, self::communities());

        self::book();
        $this->remove(self::SECOND);
        self::runBooked();
        self::assertNotContains(self::HOLDERS, self::communities());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function roles(): iterable
    {
        yield 'owner'     => ['member_owner', true];
        yield 'manager'   => ['member_manager', false];
        yield 'moderator' => ['member_moderator', false];
        yield 'member'    => ['member', false];
        yield 'banned'    => ['banned', true];
        yield 'invited'   => ['pending_user', true];
    }

    #[DataProvider('roles')]
    public function testEveryRoleIsTreatedAsInTheRegularCheck(string $role, bool $stays): void
    {
        self::book();
        foreach ([self::HOLDERS, self::DELEGATORS] as $groupId) {
            $this->members($groupId, [self::MEMBER => $role]);
        }
        $this->remove(self::FIRST, self::SECOND);
        $before = \BccRevokeWorld::$members;

        self::runBooked();
        $here = self::communities();
        self::assertSame($stays ? [self::HOLDERS, self::DELEGATORS] : [], $here);
        self::assertCount($stays ? 0 : 2, self::record());
        self::assertSame([], self::booked(), 'that was an answer');

        \BccRevokeWorld::$members = $before;
        self::regularCheck();
        self::assertSame($here, self::communities());
    }

    public function testNobodyIsAskedAboutAnOwnerOrSomebodyWhoIsNotIn(): void
    {
        foreach (['member_owner' => 'owner', 'banned' => 'not_member', 'pending_user' => 'not_member'] as $role => $answer) {
            foreach ([self::HOLDERS, self::DELEGATORS] as $groupId) {
                $this->members($groupId, [self::MEMBER => $role]);
            }
            self::assertSame($answer, OnchainPlugin::instance()->nftGroupRevokeService()->recheckMember(self::MEMBER, self::HOLDERS, true));
            self::assertSame($answer, OnchainPlugin::instance()->validatorGroupRevokeService()->recheckMember(self::MEMBER, self::DELEGATORS));
        }
        self::assertSame([], \BccRevokeWorld::$fetcherCalls);
        self::assertSame([], \CommunityCheckWorld::$chainAsked);
        self::assertSame('not_delegator_group', OnchainPlugin::instance()->validatorGroupRevokeService()->recheckMember(self::MEMBER, self::HOLDERS));
    }

    // ── a waiting time stays ────────────────────────────────────────────

    /** A zero from a source that can lag still needs a second one, hours later. */
    public function testAFirstZeroThatMayLagStillWaitsForTheSecond(): void
    {
        $this->remove(self::FIRST, self::SECOND);
        $address = '0x1111111111111111111111111111111111111111';
        $token   = '0x2222222222222222222222222222222222222222';
        $groupId = 7201;
        $this->holders($groupId, self::OTHER);
        \BccRevokeWorld::$gateConfigs[$groupId] = new GatedGroupConfig($groupId, self::OTHER, $token, 1, 56);
        \BccRevokeWorld::$identities[$groupId]  = GateIdentity::resolved($token, 'ethereum', 'evm', 56);
        \BccRevokeWorld::linkWallet(self::MEMBER, 81, self::OTHER, $address);
        \BccRevokeWorld::$tokenStandards[self::OTHER . '|' . $token] = 'ERC-1155';
        \BccRevokeWorld::$checkpoints[self::OTHER] = (object) [
            'state' => 'healthy', 'healthy_since' => gmdate('Y-m-d H:i:s', time() - 86400), 'updated_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ];
        \BccRevokeWorld::$erc1155Capable = true;
        \BccRevokeWorld::$erc1155Answers[$address . '|' . $token] = ['exact', 0];

        self::book(self::OTHER);
        self::runBooked();

        self::assertContains($groupId, self::communities());
        self::assertSame([], self::record());
        self::assertSame([], self::booked(), 'its own second look is booked, not another one of these');
        self::assertCount(1, $GLOBALS['__bcc_sched']);
        [$at, $hook, $args] = $GLOBALS['__bcc_sched'][0];
        self::assertSame([NftGroupRevokeService::RECHECK_HOOK, [self::MEMBER, $groupId]], [$hook, $args]);
        self::assertEqualsWithDelta(time() + NftGroupRevokeService::SECOND_ZERO_AFTER, $at, 5);
    }

    // ── no answer costs nobody a place ──────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function noAnswer(): iterable
    {
        yield from self::unreadable();
        yield 'wallets'           => ['wallets'];
        yield 'provider'          => ['provider'];
        yield 'regular check on'  => ['regular check on'];
        yield 'PeepSo refuses'    => ['PeepSo refuses'];
    }

    #[DataProvider('noAnswer')]
    public function testWithoutAnAnswerThePlaceStaysAndItIsAskedAgain(string $what): void
    {
        self::book();
        $this->remove(self::FIRST, self::SECOND);
        if ($what === 'provider') {
            $this->link(73, 0);
            \BccRevokeWorld::$answers = [];
            \CommunityCheckWorld::$chainDown = true;
        } elseif ($what === 'regular check on') {
            AdvisoryLock::$heldElsewhere = [NftGroupRevokeService::SWEEP_LOCK, ValidatorGroupRevokeService::SWEEP_LOCK];
        } elseif ($what === 'PeepSo refuses') {
            \BccRevokeWorld::$refusedLeaves = [self::MEMBER];
        } else {
            self::failToRead($what);
        }

        foreach ([120, 600, 3600] as $i => $wait) {
            self::runBooked();
            self::assertSame([self::HOLDERS, self::DELEGATORS], self::communities());
            self::assertSame([], self::record());
            self::assertSame([[$wait, self::HOLDERS, $i + 1], [$wait, self::DELEGATORS, $i + 1]], self::booked());
        }
        self::runBooked();
        self::assertSame([], self::booked(), 'then the regular check has it');
        self::assertSame([self::HOLDERS, self::DELEGATORS], self::communities());
    }

    public function testAnAnswerAtALaterAttemptCounts(): void
    {
        self::book();
        $this->remove(self::FIRST, self::SECOND);
        \BccRevokeWorld::$failWalletRead = true;
        self::runBooked();

        \BccRevokeWorld::$failWalletRead = false;
        self::runBooked();

        self::assertSame([], self::communities());
        self::assertSame([], self::booked());
    }

    /** It holds the lock the regular check needs. */
    public function testTheChainIsAskedForAShortTimeOnlyAndTheRegularCheckWaitsThatLong(): void
    {
        self::book();
        $this->remove(self::FIRST);
        self::runBooked();

        self::assertCount(1, \CommunityCheckWorld::$chainAsked);
        self::assertEqualsWithDelta(20, \CommunityCheckWorld::$chainAsked[0], 2);

        AdvisoryLock::reset();
        OnchainPlugin::instance()->validatorGroupRevokeService()->sweep();
        self::assertSame(['acquire:' . ValidatorGroupRevokeService::SWEEP_LOCK, 'release:' . ValidatorGroupRevokeService::SWEEP_LOCK], AdvisoryLock::$calls);
        self::assertGreaterThan(\CommunityCheckWorld::$chainAsked[0], AdvisoryLock::$waits[0]);
        self::assertNull(\CommunityCheckWorld::$chainAsked[1], 'and is not hurried itself');
    }

    // ── once ────────────────────────────────────────────────────────────

    public function testTwiceOrTogetherWithTheRegularCheckIsOneRemoval(): void
    {
        self::book();
        $booked = $GLOBALS['__bcc_sched'];
        $this->remove(self::FIRST, self::SECOND);

        self::runBooked();
        $GLOBALS['__bcc_sched'] = $booked;
        self::runBooked();
        self::regularCheck();

        self::assertCount(2, self::record());
        self::assertSame([], self::booked());
        self::assertSame([self::HOLDERS . ':' . self::MEMBER, self::DELEGATORS . ':' . self::MEMBER], \BccRevokeWorld::$leaves);
        self::assertSame(
            substr_count(implode(' ', AdvisoryLock::$calls), 'acquire:'),
            substr_count(implode(' ', AdvisoryLock::$calls), 'release:'),
            'every lock was given back'
        );
    }

    public function testAfterTheRegularCheckThereIsNothingLeftToDo(): void
    {
        self::book();
        $this->remove(self::FIRST, self::SECOND);

        self::regularCheck();
        self::assertSame(['revoke_sweep', 'revoke_sweep'], array_column(self::record(), 3), 'control');
        self::runBooked();

        self::assertCount(2, self::record());
        self::assertSame([], self::booked());
    }

    /** Deleting an account removes its wallets too, and its memberships by a way of its own. */
    public function testAnAccountThatIsGoneIsLeftAlone(): void
    {
        self::book();
        \CommunityCheckWorld::$goneAccounts = [self::MEMBER];
        $this->remove(self::FIRST, self::SECOND);

        self::runBooked();
        self::assertSame([], self::record());
        self::assertSame([], self::booked());

        self::assertTrue(self::book());
        self::assertSame([], self::booked());
    }

    public function testACommunityThatNeedsNoWalletAnyMoreKeepsTheMember(): void
    {
        self::book();
        $this->remove(self::FIRST, self::SECOND);
        \BccRevokeWorld::$gateConfigs = \BccRevokeWorld::$delegatorChains = [];

        self::runBooked();

        self::assertSame([self::HOLDERS, self::DELEGATORS], self::communities());
        self::assertSame([], self::booked());
    }
}
