<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\WalletRemovalCleanup;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The job that finishes the clean-up after a wallet was removed: when it
 * repeats, when it stops, and what it leaves alone.
 */
#[CoversClass(WalletRemovalCleanup::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletRemovalCleanupTest extends TestCase
{
    private const MEMBER = 7;
    private const LINK   = 501;
    private const POINTS = [77];
    private const CHAIN  = 4;

    /** The clock around the last attempt. */
    private static int $before = 0;
    private static int $after  = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ABSPATH' => sys_get_temp_dir() . '/', 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400] as $name => $value) {
            defined($name) || define($name, $value);
        }
        require_once __DIR__ . '/../Stubs/wallet-removal-cleanup-stubs.php';
        require_once CoreSibling::require('src/Cron/AsyncDispatcher.php');
    }

    private static function attempt(int $attempt = 0): void
    {
        \CleanupWorld::$steps = [];
        self::$before = time();
        WalletRemovalCleanup::run(self::MEMBER, self::LINK, self::POINTS, $attempt, self::CHAIN);
        self::$after = time();
    }

    /** The waiting attempts, and the moment each is stored for. @return array<int, int> */
    private static function waiting(): array
    {
        $out = [];
        foreach (\CleanupWorld::$jobs as $key => $at) {
            self::assertStringStartsWith('bcc_wallet_removal_cleanup [7,501,[77],', $key);
            self::assertStringEndsWith(',4]', $key, 'the chain goes along with every attempt');
            $out[(int) explode(',', $key)[3]] = $at;
        }

        return $out;
    }

    /**
     * Only this attempt waits, $seconds after the job ran. The job reads the
     * clock itself, so its moment lies between the two readings around it:
     * exact within one second, and still right when a second passes there.
     */
    private static function assertWaits(int $attempt, int $seconds): void
    {
        $waiting = self::waiting();
        self::assertSame([$attempt], array_keys($waiting));
        self::assertGreaterThanOrEqual(self::$before + $seconds, $waiting[$attempt], 'too early');
        self::assertLessThanOrEqual(self::$after + $seconds, $waiting[$attempt], 'too late');
    }

    // ── storing it ──────────────────────────────────────────────────────

    public function testItIsStoredOnceAndASecondTryCounts(): void
    {
        self::assertTrue(WalletRemovalCleanup::store(self::MEMBER, self::LINK, self::POINTS, self::CHAIN));
        self::assertTrue(WalletRemovalCleanup::store(self::MEMBER, self::LINK, self::POINTS, self::CHAIN), 'refused by WordPress, and already waiting');
        self::assertSame([0], array_keys(self::waiting()));
    }

    public function testWhatWordPressDidNotTakeIsNotStored(): void
    {
        \CleanupWorld::$refuseJobs = true;
        self::assertFalse(WalletRemovalCleanup::store(self::MEMBER, self::LINK, self::POINTS, self::CHAIN));

        // Control: a job for another wallet doesn't count.
        \CleanupWorld::$jobs = [\CleanupWorld::key(WalletRemovalCleanup::HOOK, [self::MEMBER, 999, self::POINTS, 0, self::CHAIN]) => time()];
        self::assertFalse(WalletRemovalCleanup::store(self::MEMBER, self::LINK, self::POINTS, self::CHAIN));
    }

    // ── one round ───────────────────────────────────────────────────────

    public function testEverythingGoneEndsIt(): void
    {
        self::attempt();

        self::assertSame([
            'stored', 'link',
            'holdings:501', 'selections:501:7', 'delegations:501', 'collections:501', 'validators:501', 'data-read-back',
            'points:77:7', 'points-read-back',
            'groups:7:4',
            'account', 'wallets', 'bcc_trust_quest_signal_revoke:7:connect_wallet', 'quest-read-back', 'page', 'bonus:70:7',
        ], \CleanupWorld::$steps, 'the next attempt is stored before anything else');
        self::assertSame([], self::waiting());
        self::assertSame([], \CleanupWorld::$errors);
    }

    /** @return iterable<string, array{string, string}> */
    public static function troubles(): iterable
    {
        foreach (['holdings:501', 'data-read-back', 'points:77:7', 'points-read-back', 'groups:7:4', 'account', 'wallets', 'quest-read-back', 'page', 'bonus:70:7'] as $step) {
            yield $step . ' fails' => [$step, 'failing'];
        }
        foreach (['data-read-back', 'points-read-back', 'groups:7:4', 'quest-read-back'] as $step) {
            yield $step . ' finds something' => [$step, 'left'];
        }
    }

    #[DataProvider('troubles')]
    public function testWhateverIsNotGoneIsTriedAgain(string $step, string $how): void
    {
        \CleanupWorld::$$how = [$step];
        self::attempt();

        self::assertWaits(1, 60);
        self::assertContains('link', \CleanupWorld::$steps);
        self::assertContains('points:77:7', \CleanupWorld::$steps, 'the other steps still ran');
        self::assertContains('account', \CleanupWorld::$steps);

        // The next attempt gets through.
        \CleanupWorld::$$how = [];
        \CleanupWorld::$jobs = [];
        self::attempt(1);
        self::assertSame([], self::waiting());
    }

    /** Nothing else repeats a bonus that was neither written nor queued. */
    public function testABonusThatWasNeitherWrittenNorQueuedIsTriedAgain(): void
    {
        \CleanupWorld::$bonus = 'failed';
        self::attempt();
        self::assertWaits(1, 60);

        \CleanupWorld::$jobs  = [];
        \CleanupWorld::$bonus = 'queued';
        self::attempt();
        self::assertSame([], self::waiting(), 'the retry queue has it');
    }

    /** Nothing comes back for it then, so it has to be in the log. */
    public function testANextAttemptThatWasNotStoredIsReported(): void
    {
        \CleanupWorld::$left = ['data-read-back'];
        self::attempt();
        self::assertSame([], \CleanupWorld::$errors, 'control: stored, so it is not the end');

        \CleanupWorld::$jobs       = [];
        \CleanupWorld::$refuseJobs = true;
        self::attempt();
        self::assertCount(1, \CleanupWorld::$errors);

        // All gone in this round: nothing had to come back.
        \CleanupWorld::$left   = [];
        \CleanupWorld::$errors = [];
        self::attempt();
        self::assertSame([], \CleanupWorld::$errors);
    }

    /** Such a job was stored by the release before this one. */
    public function testAJobStoredWithoutTheChainStillRuns(): void
    {
        WalletRemovalCleanup::run(self::MEMBER, self::LINK, self::POINTS, 0);

        self::assertContains('groups:7:0', \CleanupWorld::$steps);
        self::assertSame([], \CleanupWorld::$jobs);
    }

    // ── when it stops ───────────────────────────────────────────────────

    public function testTheGapsGrowAndTheLastAttemptSaysSo(): void
    {
        \CleanupWorld::$left = ['data-read-back'];
        foreach ([60, 300, 1800, 21600, 86400] as $attempt => $seconds) {
            \CleanupWorld::$jobs = [];
            self::attempt($attempt);
            self::assertWaits($attempt + 1, $seconds);
            self::assertSame([], \CleanupWorld::$errors);
        }

        \CleanupWorld::$jobs = [];
        self::attempt(5);
        self::assertSame([], self::waiting());
        self::assertSame(['[bcc-onchain] wallet removal clean-up ends here, something is left'], \CleanupWorld::$errors);
    }

    /** The job can run before the wallet is gone, or the removal was refused after it was stored. */
    public function testAWalletThatIsStillLinkedLosesNothing(): void
    {
        \CleanupWorld::$linked = true;
        foreach ([0, 1, 2] as $attempt) {
            \CleanupWorld::$jobs = [];
            self::attempt($attempt);
            self::assertSame(['stored', 'link'], \CleanupWorld::$steps);
            self::assertSame([$attempt + 1], array_keys(self::waiting()));
        }

        \CleanupWorld::$jobs = [];
        self::attempt(3);
        self::assertSame(['stored', 'link'], \CleanupWorld::$steps);
        self::assertSame([], self::waiting(), 'then it was not removed, and the job ends');
        self::assertSame([], \CleanupWorld::$errors);
    }

    public function testALinkThatCannotBeReadCountsAsStillThere(): void
    {
        \CleanupWorld::$failing = ['link'];
        self::attempt();

        self::assertSame(['stored', 'link'], \CleanupWorld::$steps);
        self::assertWaits(1, 60);
    }

    // ── the member ──────────────────────────────────────────────────────

    public function testAMemberWithAnotherWalletKeepsTheQuest(): void
    {
        \CleanupWorld::$wallets = [(object) ['id' => 502]];
        self::attempt();

        self::assertNotContains('bcc_trust_quest_signal_revoke:7:connect_wallet', \CleanupWorld::$steps);
        self::assertSame([], self::waiting());
    }

    public function testWalletsThatCannotBeReadDoNotCostTheQuest(): void
    {
        \CleanupWorld::$failing = ['wallets'];

        try {
            WalletRemovalCleanup::settleQuest(self::MEMBER);
            self::fail('must not answer');
        } catch (\RuntimeException) {
        }
        self::assertSame(['wallets'], \CleanupWorld::$steps);
    }

    /** Computing them again could write rows back for an account that is gone. */
    public function testADeletedAccountGetsNoQuestAndNoSelfPage(): void
    {
        \CleanupWorld::$accountExists = false;
        \CleanupWorld::$bonusPage     = 5000;
        self::attempt();
        self::assertSame(['account', 'page'], array_slice(\CleanupWorld::$steps, -2));
        self::assertSame([], self::waiting());

        \CleanupWorld::$bonusPage = 70;
        self::attempt();
        self::assertSame(['account', 'page', 'bonus:70:7'], array_slice(\CleanupWorld::$steps, -3), 'a page it owned is still computed');
    }

    public function testAMemberWithoutAPageHasNoBonus(): void
    {
        \CleanupWorld::$bonusPage = 0;
        self::attempt();

        self::assertSame('page', \CleanupWorld::$steps[array_key_last(\CleanupWorld::$steps)]);
        self::assertSame([], self::waiting());
    }
}
