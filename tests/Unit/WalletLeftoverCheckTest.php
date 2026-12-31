<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\WalletLeftoverCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The daily look for what removed wallets left behind: what it counts, where
 * it goes on the next day, and that it changes nothing unless told to.
 */
#[CoversClass(WalletLeftoverCheck::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletLeftoverCheckTest extends TestCase
{
    private const PLACE = 'bcc_trust_wallet_leftover_place';

    protected function setUp(): void
    {
        parent::setUp();
        defined('ABSPATH') || define('ABSPATH', sys_get_temp_dir() . '/');
        require_once __DIR__ . '/../Stubs/wallet-leftover-stubs.php';

        foreach (array_keys(\LeftoverWorld::$rows) as $part) {
            \LeftoverWorld::$rows[$part] = [3 => false, 5 => true, 8 => true];
        }
        \LeftoverWorld::$pages = [
            20 => [5.0, 7, 5.0],
            21 => [5.0, 7, 1.0],
            22 => [1.0, 7, 5.0],
            23 => [5.0, 0, 0.0], // nobody owns it
        ];
    }

    /** @return array<string, int> */
    private static function counts(string $part): array
    {
        $line = \LeftoverWorld::$lines[$part] ?? [];
        unset($line['round_complete'], $line['repair']);

        return $line;
    }

    public function testItCountsAndChangesNothing(): void
    {
        WalletLeftoverCheck::run();

        foreach (['link_data', 'points', 'claims', 'quest'] as $part) {
            self::assertSame(['seen' => 3, 'left' => 2], self::counts($part), $part);
        }
        self::assertSame(['seen' => 4, 'too_high' => 1, 'too_low' => 1, 'without_owner' => 1], self::counts('bonus'));
        self::assertSame([], \LeftoverWorld::$writes);
        self::assertSame([], \LeftoverWorld::$errors);
    }

    /** @return iterable<string, array{mixed}> */
    public static function notTheSwitch(): iterable
    {
        yield 'false' => [false];
        yield 'a string' => ['true'];
        yield 'a number' => [1];
    }

    #[DataProvider('notTheSwitch')]
    public function testOnlyTrueTurnsTheRepairsOn(mixed $value): void
    {
        define('BCC_WALLET_LEFTOVERS_REPAIR', $value);
        WalletLeftoverCheck::run();
        self::assertSame([], \LeftoverWorld::$writes);
    }

    public function testSwitchedOnItRepairsWhatIsLeftButNoClaimAndNoPageWithoutAnOwner(): void
    {
        define('BCC_WALLET_LEFTOVERS_REPAIR', true);
        WalletLeftoverCheck::run();

        self::assertSame([
            'link_data:5', 'link_data:8',
            'points:5:1005', 'points:8:1008',
            'quest:1005', 'quest:1008',
            'bonus:21:7', 'bonus:22:7',
        ], \LeftoverWorld::$writes);
    }

    public function testItGoesOnWhereItStoppedAndStartsOverAtTheEnd(): void
    {
        \LeftoverWorld::$rows['points'] = array_fill_keys(range(1, 700), true);

        WalletLeftoverCheck::run();
        self::assertSame(['round_complete' => false, 'repair' => false, 'seen' => 500, 'left' => 500], \LeftoverWorld::$lines['points']);

        WalletLeftoverCheck::run();
        self::assertSame(['round_complete' => true, 'repair' => false, 'seen' => 700, 'left' => 700], \LeftoverWorld::$lines['points'], 'the counts are of the whole round');

        WalletLeftoverCheck::run();
        self::assertSame(['points:0', 'points:500', 'points:0'], array_values(preg_grep('/^points/', \LeftoverWorld::$reads) ?: []));
    }

    public function testThePagesGoOnTheSameWay(): void
    {
        \LeftoverWorld::$pages = array_fill_keys(range(1, 60), [5.0, 7, 1.0]);

        WalletLeftoverCheck::run();
        self::assertSame(['round_complete' => false, 'repair' => false, 'seen' => 50, 'too_high' => 50], \LeftoverWorld::$lines['bonus']);
        WalletLeftoverCheck::run();
        self::assertSame(['round_complete' => true, 'repair' => false, 'seen' => 60, 'too_high' => 60], \LeftoverWorld::$lines['bonus']);
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function linksThatSayNothing(): iterable
    {
        yield 'could not be read' => [['links'], true];
        yield 'an empty table' => [[], false];
    }

    /** @param list<string> $failing */
    #[DataProvider('linksThatSayNothing')]
    public function testWithoutTheLinksNothingIsLookedAt(array $failing, bool $anyLink): void
    {
        define('BCC_WALLET_LEFTOVERS_REPAIR', true);
        \LeftoverWorld::$failing = $failing;
        \LeftoverWorld::$anyLink = $anyLink;
        WalletLeftoverCheck::run();

        self::assertSame([], \LeftoverWorld::$reads);
        self::assertSame([], \LeftoverWorld::$writes);
        self::assertSame([], \LeftoverWorld::$options);
        self::assertCount(1, \LeftoverWorld::$errors);
    }

    public function testAPartThatFailsKeepsItsPlaceAndTheOthersRun(): void
    {
        \LeftoverWorld::$options[self::PLACE] = ['points' => ['after' => 4, 'counts' => ['seen' => 9]]];
        \LeftoverWorld::$failing = ['points'];
        WalletLeftoverCheck::run();

        self::assertSame(['after' => 4, 'counts' => ['seen' => 9]], \LeftoverWorld::$options[self::PLACE]['points']);
        self::assertSame(['link_data', 'claims', 'quest', 'bonus'], array_keys(\LeftoverWorld::$lines));
        self::assertCount(1, \LeftoverWorld::$errors);
    }

    /** "Could not compute it" is not "it should be 0". */
    public function testABonusThatCannotBeComputedIsNoDifference(): void
    {
        define('BCC_WALLET_LEFTOVERS_REPAIR', true);
        \LeftoverWorld::$pages[21][2] = null;
        WalletLeftoverCheck::run();

        self::assertSame(['seen' => 4, 'too_low' => 1, 'without_owner' => 1], self::counts('bonus'));
        self::assertNotContains('bonus:21:7', \LeftoverWorld::$writes);
        self::assertContains('bonus:22:7', \LeftoverWorld::$writes, 'the pages behind it are still looked at');
        self::assertCount(1, \LeftoverWorld::$errors);
    }

    /** The column has two decimals. */
    public function testARoundingDifferenceIsNoDifference(): void
    {
        \LeftoverWorld::$pages = [20 => [3.33, 7, 3.3333], 21 => [3.34, 7, 3.3333]];
        WalletLeftoverCheck::run();
        self::assertSame(['seen' => 2, 'too_high' => 1], self::counts('bonus'));
    }

    public function testItStopsByItselfAndGoesOnBehindTheLastPage(): void
    {
        // The clock is read once at the start, before each of the five parts
        // and before each page: the second page is the one too many.
        \LeftoverWorld::$tick = 1.6;
        WalletLeftoverCheck::run();

        self::assertSame(['round_complete' => false, 'repair' => false, 'seen' => 1], \LeftoverWorld::$lines['bonus']);
        self::assertSame(20, \LeftoverWorld::$options[self::PLACE]['bonus']['after']);

        \LeftoverWorld::$tick = 0.0;
        WalletLeftoverCheck::run();
        self::assertSame(4, self::counts('bonus')['seen'], 'every page once');
    }

    public function testASecondRunAtTheSameTimeDoesNothing(): void
    {
        \LeftoverWorld::$lockFree = false;
        WalletLeftoverCheck::run();
        self::assertSame([], \LeftoverWorld::$reads);
    }

    /** The refresh can use up the request's time, so this one goes first. */
    public function testItRunsDailyBeforeTheRefresh(): void
    {
        self::assertStringContainsString(
            "add_action('bcc_onchain_daily_refresh', [\\BCC\\Trust\\Onchain\\Services\\WalletLeftoverCheck::class, 'run'], 5);",
            (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php')
        );
    }
}
