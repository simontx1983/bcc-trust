<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Services\ScoreOverrideLedger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The undo ledger through its REAL user-meta calls, over a store that removes
 * backslashes on saving as WordPress does (tests/Stubs/wp-user-meta-stubs.php).
 * ScoreOverrideLedgerTest replaces those calls, so it cannot see any of this.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ScoreOverrideLedgerStorageTest extends TestCase
{
    private const USER  = 31;
    private const PAGES = [10 => ['delta' => 5.0, 'prev_pin' => null]];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/wp-user-meta-stubs.php';
        $GLOBALS['__bcc_user_meta'] = [];
        Logger::$errors             = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_user_meta']);
    }

    /** @return iterable<string, array{string}> */
    public static function reasons(): iterable
    {
        yield 'double quotes' => ['Reported as "spam" twice'];
        yield 'single quotes' => ["The member's own request"];
        yield 'a line break'  => ["First line\nSecond line"];
        yield 'a backslash'   => ['Path C:\new\table'];
        yield 'an accent'     => ['Réputation vérifiée'];
        yield 'a slash'       => ['See https://example.test/a/b'];
        yield 'all of them'   => ["\"é\"\n'\\' \\\" \\n /"];
    }

    #[DataProvider('reasons')]
    public function testAReasonIsKeptExactlyAndEveryOverrideStaysUndoable(string $reason): void
    {
        $ledger = new ScoreOverrideLedger();
        $first  = $ledger->push(self::USER, 1, 60, 'plain', '2026-12-01 00:00:00', self::PAGES);
        $second = $ledger->push(self::USER, 1, 70, $reason, '2026-12-02 00:00:00', self::PAGES);
        $third  = $ledger->push(self::USER, 1, 80, 'plain again', '2026-12-03 00:00:00', self::PAGES);

        self::assertSame($third, $ledger->latestUndoable(self::USER)['id'] ?? null);
        self::assertTrue($ledger->markUndone(self::USER, $third));

        $entry = $ledger->latestUndoable(self::USER);
        self::assertSame($second, $entry['id'] ?? null);
        self::assertSame($reason, $entry['reason'] ?? null);
        self::assertSame(5.0, $entry['pages']['10']['delta'] ?? null);
        self::assertTrue($ledger->markUndone(self::USER, $second));

        self::assertSame($first, $ledger->latestUndoable(self::USER)['id'] ?? null, 'the earlier override is still there');
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadableValues(): iterable
    {
        yield 'broken JSON'        => ['[{"id":"a1","reason":"said "no"","pages":[]}]'];
        yield 'JSON, not a ledger' => ['5'];
        yield 'not a string'       => [['id' => 'a1']];
    }

    #[DataProvider('unreadableValues')]
    public function testAStoredValueThatCannotBeReadIsNeverReplaced(mixed $stored): void
    {
        $GLOBALS['__bcc_user_meta'][self::USER][ScoreOverrideLedger::META] = $stored;
        $ledger = new ScoreOverrideLedger();

        self::assertSame('', $ledger->push(self::USER, 1, 70, 'r', 't', self::PAGES), 'reported as not recorded');
        self::assertSame($stored, $GLOBALS['__bcc_user_meta'][self::USER][ScoreOverrideLedger::META]);
        self::assertCount(1, Logger::$errors);
        self::assertNull($ledger->latestUndoable(self::USER));
        self::assertFalse($ledger->markUndone(self::USER, 'a1'));
    }

    public function testAnEmptyLedgerIsReadableAndCanBeAddedTo(): void
    {
        $GLOBALS['__bcc_user_meta'][self::USER][ScoreOverrideLedger::META] = '[]';

        self::assertNotSame('', (new ScoreOverrideLedger())->push(self::USER, 1, 70, 'r', 't', self::PAGES));
    }

    /** The store answers "saved" but holds something else. */
    public function testAWriteThatDoesNotReadBackAsWrittenIsReportedAsFailed(): void
    {
        $ledger = new class extends ScoreOverrideLedger {
            protected function writeMeta(int $userId, string $json): bool
            {
                parent::writeMeta($userId, substr($json, 0, -1));

                return true;
            }
        };

        self::assertSame('', $ledger->push(self::USER, 1, 70, 'r', 't', self::PAGES));
    }

    public function testAnEntryThatCannotBeEncodedIsReportedAndNothingIsWritten(): void
    {
        $ledger = new ScoreOverrideLedger();
        $id     = $ledger->push(self::USER, 1, 70, 'r', 't', self::PAGES);

        self::assertSame('', $ledger->push(self::USER, 1, 70, 'r', 't', [10 => ['delta' => INF, 'prev_pin' => null]]));
        self::assertSame($id, $ledger->latestUndoable(self::USER)['id'] ?? null);
    }
}
