<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Core\Services\CronService;
use BCC\Trust\Onchain\Services\SignalRefreshService;
use BCC\Trust\Onchain\Services\WalletSignalWriteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What the services do with the answer of a points write: the member a row
 * left has their bonus recomputed too, and a write that stored nothing is not
 * reported as points. Removing one wallet leaves the member's others alone.
 */
#[CoversClass(SignalRefreshService::class)]
#[CoversClass(WalletSignalWriteService::class)]
#[CoversClass(CronService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PointsMoveWithTheWalletTest extends TestCase
{
    private const MEMBER   = 7;
    private const PAGE     = 70;
    private const PREVIOUS = 9;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
        require_once __DIR__ . '/../Stubs/points-move-stubs.php';
    }

    public function testRefreshingAMovedWalletRecomputesBothMembers(): void
    {
        \PointsWorld::$written = ['stored' => true, 'moved_from' => self::PREVIOUS];

        $row = SignalRefreshService::fetchAndStoreWallet(self::MEMBER, self::PAGE, 'ethereum', '0xabc');

        self::assertSame(5.0, $row['score_contribution'] ?? null);
        self::assertSame(['write:7', 'member:9', 'page:70:7'], \PointsWorld::$steps);
    }

    public function testRefreshingAWalletThatIsGoneReportsNoPointsAndRecomputesThePage(): void
    {
        \PointsWorld::$written = ['stored' => false, 'moved_from' => 0];

        self::assertNull(SignalRefreshService::fetchAndStoreWallet(self::MEMBER, self::PAGE, 'ethereum', '0xabc'));
        self::assertSame(['write:7', 'page:70:7'], \PointsWorld::$steps);
    }

    public function testThePageRefreshDoesTheSame(): void
    {
        \PointsWorld::$written = ['stored' => true, 'moved_from' => self::PREVIOUS];
        self::assertCount(1, SignalRefreshService::fetchAndStoreForPage(self::PAGE));
        self::assertSame(['write:7', 'member:9', 'page:70:7'], \PointsWorld::$steps);

        \PointsWorld::$steps   = [];
        \PointsWorld::$written = ['stored' => false, 'moved_from' => 0];
        self::assertSame([], SignalRefreshService::fetchAndStoreForPage(self::PAGE));
        self::assertSame(['write:7', 'page:70:7'], \PointsWorld::$steps);
    }

    /** The sum can still be wrong: a wallet may have gone since the last time. */
    public function testAPageWithOnlyFreshRowsIsRecomputedToo(): void
    {
        \PointsWorld::$cachedFor = self::MEMBER;

        self::assertCount(1, SignalRefreshService::fetchAndStoreForPage(self::PAGE));
        self::assertSame(['page:70:7'], \PointsWorld::$steps);
    }

    /** What is stored decides, so a refresh with nothing new still brings a new page up to date. */
    public function testAPageIsRecomputedWithoutAnyNewSignal(): void
    {
        \PointsWorld::$providerAnswers = false;
        self::assertSame([], SignalRefreshService::fetchAndStoreForPage(self::PAGE));
        self::assertSame(['page:70:7'], \PointsWorld::$steps, 'the provider did not answer');

        \PointsWorld::$steps   = [];
        \PointsWorld::$wallets = [];
        self::assertSame([], SignalRefreshService::fetchAndStoreForPage(self::PAGE));
        self::assertSame(['page:70:7'], \PointsWorld::$steps, 'no wallet to refresh');
    }

    public function testAFreshRowOfAnotherMemberDoesNotStopTheRefresh(): void
    {
        \PointsWorld::$cachedFor = self::PREVIOUS;
        SignalRefreshService::fetchAndStoreWallet(self::MEMBER, self::PAGE, 'ethereum', '0xabc');
        self::assertSame([self::MEMBER], \PointsWorld::$cacheAskedFor);
        self::assertContains('write:7', \PointsWorld::$steps);

        // Control: the member's own fresh row does.
        \PointsWorld::$cachedFor = self::MEMBER;
        \PointsWorld::$steps     = [];
        SignalRefreshService::fetchAndStoreWallet(self::MEMBER, self::PAGE, 'ethereum', '0xabc');
        self::assertSame([], \PointsWorld::$steps);
    }

    public function testLinkingAWalletThatMovedRecomputesBothMembers(): void
    {
        \PointsWorld::$written = ['stored' => true, 'moved_from' => self::PREVIOUS];
        (new WalletSignalWriteService())->upsertTrustSignal(self::MEMBER, 'ethereum', '0xabc', 'none');
        self::assertSame(['write:7', 'member:9', 'member:7'], \PointsWorld::$steps);

        // Control: a wallet nobody had before moves no points.
        \PointsWorld::$steps   = [];
        \PointsWorld::$written = ['stored' => true, 'moved_from' => 0];
        (new WalletSignalWriteService())->upsertTrustSignal(self::MEMBER, 'ethereum', '0xabc', 'none');
        self::assertSame(['write:7'], \PointsWorld::$steps);
    }

    public function testAnAddedWalletGetsItsRowUnlessALinkedOneHasIt(): void
    {
        CronService::registerCacheInvalidation();
        $added = \PointsWorld::$listeners['bcc_wallet_verified'];

        // A row left by a wallet that is gone is not in this list.
        $added(self::MEMBER, 'ethereum', '0xabc');
        self::assertSame(['bust:7', 'signals:getAllForUser', 'signals:upsert'], \PointsWorld::$steps);

        \PointsWorld::$steps         = [];
        \PointsWorld::$linkedSignals = ['ethereum' => (object) ['role' => 'none']];
        $added(self::MEMBER, 'ethereum', '0xabc');
        self::assertSame(['bust:7', 'signals:getAllForUser'], \PointsWorld::$steps);
    }

    public function testRemovingAWalletLeavesTheMembersOtherWalletsAlone(): void
    {
        CronService::registerCacheInvalidation();
        (\PointsWorld::$listeners['bcc_wallet_disconnected'])(self::MEMBER, 'ethereum', '0xabc');

        self::assertSame(['bust:7'], \PointsWorld::$steps, 'only the page cache');
    }
}
