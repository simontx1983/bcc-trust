<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\AuditLogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * AuditLogRepository::archiveBatch(), against a REAL database: MySQL, and
 * MariaDB (the production engine, with production's server settings) through
 * the `mariadb` group. The multi-table DELETE with a JOIN, the `<=>` match and
 * INSERT IGNORE … SELECT must work on both engines.
 *
 * The guarantee under test: a row leaves the live activity table only when
 * the archive holds its copy. The copy and the delete act on the same rows,
 * chosen by primary key, inside one transaction.
 *
 * The scenarios are the ones a single small batch never shows:
 *   - more old rows than one batch (the copy and the delete must pick the
 *     same rows);
 *   - rows an earlier interrupted run already copied (they must not hold up
 *     the batch, and must still leave the live table);
 *   - a delete that fails after the copy ran (nothing may be lost, and the
 *     copy is rolled back);
 *   - an archive row with the same id but different content (the live row
 *     must stay), one column at a time, and the warning naming the rows
 *     that stayed;
 *   - a copy or delete that fails (the log carries the database's error,
 *     read before the rollback), and a deadlock (retried, every row moved
 *     once).
 *
 * The fixture rows carry a real binary IP (IPv4 and IPv6 in VARBINARY(16)),
 * meta, and some NULLs in both, and their dates run opposite to their ids.
 *
 * The unit suite can't observe any of this: its `$wpdb` double answers
 * queued fixtures whatever the SQL says.
 */
#[Group('integration')]
#[Group('mariadb')]
final class AuditLogArchiveBatchIntegrationTest extends TestCase
{
    private const ACTION = 'itest_archive_batch';

    private static string $activity = '';
    private static string $archive  = '';

    private AuditLogRepository $repo;

    public static function setUpBeforeClass(): void
    {
        self::$activity = TableRegistry::activity();
        self::$archive  = TableRegistry::activityArchive();
    }

    protected function setUp(): void
    {
        $this->repo = new AuditLogRepository();
        Logger::reset();

        // archiveBatch() takes the OLDEST eligible ids first. An aged row
        // left by something else would take a place in the batch and make
        // the counts below wrong for a reason unrelated to the code.
        $foreign = (int) $GLOBALS['wpdb']->get_var(
            'SELECT COUNT(*) FROM `' . self::$activity . "`
             WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)
               AND action NOT LIKE 'itest\\_%'"
        );
        self::assertSame(0, $foreign, 'precondition: no aged activity rows besides this test\'s own');
    }

    protected function tearDown(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM `' . self::$activity . "` WHERE action LIKE 'itest\\_%'");
        $wpdb->query('DELETE FROM `' . self::$archive . "` WHERE action LIKE 'itest\\_%'");
    }

    public function testABacklogLargerThanOneBatchMovesTheSameRowsItCopies(): void
    {
        $ids = $this->agedRows(5);

        self::assertSame(3, $this->repo->archiveBatch(3), 'one full batch is copied');

        $first = array_slice($ids, 0, 3);
        $rest  = array_slice($ids, 3);
        self::assertSame($first, $this->idsIn(self::$archive, $ids), 'the batch is the lowest ids');
        self::assertSame($rest, $this->idsIn(self::$activity, $ids), 'exactly the copied rows left the live table');

        self::assertSame(2, $this->repo->archiveBatch(3), 'the next run takes the rest');
        self::assertSame($ids, $this->idsIn(self::$archive, $ids));
        self::assertSame([], $this->idsIn(self::$activity, $ids));
    }

    public function testABatchOfAlreadyCopiedRowsStillLeavesTheLiveTable(): void
    {
        $ids = $this->agedRows(3);
        $this->copyToArchive($ids); // what an interrupted earlier run leaves behind

        self::assertSame(0, $this->repo->archiveBatch(3), 'nothing new to copy');
        self::assertSame([], $this->idsIn(self::$activity, $ids), 'their copies are proven, so they leave the live table');
        self::assertSame($ids, $this->idsIn(self::$archive, $ids), 'each archived exactly once');

        $later = $this->agedRows(2);
        self::assertSame(2, $this->repo->archiveBatch(3), 'the job is not stuck on them');
        self::assertSame([], $this->idsIn(self::$activity, $later));
    }

    public function testAlreadyCopiedRowsMixedWithNewOnesAreAllMovedOnce(): void
    {
        $ids = $this->agedRows(4);
        $this->copyToArchive(array_slice($ids, 0, 2));

        self::assertSame(2, $this->repo->archiveBatch(10), 'only the two new rows are copied');
        self::assertSame([], $this->idsIn(self::$activity, $ids));
        self::assertSame($ids, $this->idsIn(self::$archive, $ids));
    }

    public function testAFailedDeleteRollsTheCopyBackAndLosesNothing(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $ids  = $this->agedRows(2);

        $wpdb->failQueriesMatching  = '/^\s*DELETE l FROM/i';
        $wpdb->injectedErrorMessage = 'itest: the delete failed';
        try {
            $copied = $this->repo->archiveBatch(10);
        } finally {
            $hits = $wpdb->injectedFailures;
            $wpdb->clearFaultInjection();
        }

        self::assertSame(1, $hits, 'precondition: the archive delete was the statement that failed');
        self::assertSame(0, $copied, 'a failed run reports nothing archived');
        self::assertSame($ids, $this->idsIn(self::$activity, $ids), 'no live row is lost');
        self::assertSame([], $this->idsIn(self::$archive, $ids), 'the copy was rolled back with the delete');
        self::assertStringContainsString(
            'itest: the delete failed',
            (string) ($this->failureError()['error'] ?? ''),
            'the log carries the database error, read before the rollback cleared it'
        );

        self::assertSame(2, $this->repo->archiveBatch(10), 'the next run starts again from the same rows');
        self::assertSame([], $this->idsIn(self::$activity, $ids));
        self::assertSame($ids, $this->idsIn(self::$archive, $ids));
    }

    public function testALiveRowIsKeptWhenTheArchiveHoldsADifferentRowUnderItsId(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        [$id] = $this->agedRows(1);

        $inserted = $wpdb->query($wpdb->prepare(
            'INSERT INTO `' . self::$archive . '` (id, user_id, action, target_type, target_id, ip_address, created_at, meta)
             VALUES (%d, 2, %s, %s, 2, NULL, DATE_SUB(NOW(), INTERVAL 400 DAY), NULL)',
            $id,
            self::ACTION . '_other',
            'itest'
        ));
        self::assertSame(1, $inserted, 'precondition: the archive holds a different row under the live row\'s id');

        self::assertSame(0, $this->repo->archiveBatch(10));
        self::assertSame([$id], $this->idsIn(self::$activity, [$id]), 'the live row stays: its copy was never made');
        self::assertSame(
            self::ACTION . '_other',
            (string) $wpdb->get_var($wpdb->prepare('SELECT action FROM `' . self::$archive . '` WHERE id = %d', $id)),
            'the archive row is left as it was'
        );
        self::assertSame([$id], $this->keptWarning()['kept_ids'] ?? null, 'the warning names the row that stayed');
    }

    /**
     * One column at a time: the archive holds the live row's exact copy
     * except for that one column. Each SET clause changes the ARCHIVE row.
     *
     * @return array<string, array{0: string}>
     */
    public static function oneColumnDiffers(): array
    {
        return [
            'user_id'              => ['user_id = user_id + 1'],
            'action'               => ["action = '" . self::ACTION . "_other'"],
            'target_type'          => ["target_type = 'itest_other'"],
            'target_id'            => ['target_id = target_id + 1'],
            'created_at'           => ['created_at = created_at - INTERVAL 1 SECOND'],
            'ip_address, other IP' => ["ip_address = UNHEX('" . self::hexIp('2001:db8::ff') . "')"],
            'ip_address, NULL'     => ['ip_address = NULL'],
            'meta, other text'     => ["meta = CONCAT(meta, '!')"],
            'meta, NULL'           => ['meta = NULL'],
        ];
    }

    #[DataProvider('oneColumnDiffers')]
    public function testALiveRowStaysWhenItsArchiveCopyDiffersInOneColumn(string $change): void
    {
        $wpdb = $GLOBALS['wpdb'];
        [$id] = $this->agedRows(1); // a binary IPv4 address and meta, both set
        $this->copyToArchive([$id]);
        $changed = $wpdb->query('UPDATE `' . self::$archive . '` SET ' . $change . ' WHERE id = ' . $id);
        self::assertSame(1, $changed, 'precondition: the archive copy now differs in that one column');

        self::assertSame(0, $this->repo->archiveBatch(10), 'nothing new to copy');
        self::assertSame([$id], $this->idsIn(self::$activity, [$id]), 'the live row stays');
        self::assertSame([$id], $this->idsIn(self::$archive, [$id]), 'the archive row is left in place');
        self::assertSame([$id], $this->keptWarning()['kept_ids'] ?? null, 'the warning names the row that stayed');
    }

    public function testTheWarningNamesAtMostTenRowsThatStayedLowestFirst(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $ids  = $this->agedRows(12);
        $this->copyToArchive($ids);
        $changed = $wpdb->query('UPDATE `' . self::$archive . '` SET target_id = target_id + 100 WHERE id IN (' . implode(',', $ids) . ')');
        self::assertSame(12, $changed, 'precondition: no archive copy matches its live row');

        self::assertSame(0, $this->repo->archiveBatch(20));
        self::assertSame($ids, $this->idsIn(self::$activity, $ids), 'all twelve stay');
        $warning = $this->keptWarning();
        self::assertSame(12, $warning['batch'] ?? null);
        self::assertSame(0, $warning['deleted'] ?? null);
        self::assertSame(array_slice($ids, 0, 10), $warning['kept_ids'] ?? null, 'ten ids, the lowest first');
    }

    public function testAFailedSampleReadStillWritesTheWarningAndThrowsNothing(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        [$id] = $this->agedRows(1);
        $this->copyToArchive([$id]);
        $changed = $wpdb->query('UPDATE `' . self::$archive . '` SET target_id = target_id + 1 WHERE id = ' . $id);
        self::assertSame(1, $changed, 'precondition: the archive copy does not match its live row');

        // Only the sample read has `WHERE id IN (` one space after the table
        // name: the batch's own read selects by age on a new line, and this
        // test's helpers run after the fault is cleared.
        $wpdb->failQueriesMatching  = '/SELECT id FROM \S+ WHERE id IN \(/';
        $wpdb->injectedErrorMessage = 'itest: the sample read failed';
        try {
            $copied = $this->repo->archiveBatch(10);
        } finally {
            $hits = $wpdb->injectedFailures;
            $wpdb->clearFaultInjection();
        }

        self::assertSame(1, $hits, 'precondition: the sample read was the statement that failed');
        self::assertSame(0, $copied, 'the run returns normally, nothing thrown');
        self::assertSame([$id], $this->idsIn(self::$activity, [$id]), 'the live row stays');
        self::assertSame([], $this->keptWarning()['kept_ids'] ?? null, 'the warning still goes out, with no ids');
        $readError = $this->context('error', '[' . AuditLogRepository::class . '] read failed — empty result is NOT "no rows"');
        self::assertSame('archiveBatch', $readError['method'] ?? null, 'the failed read is logged');
        self::assertStringContainsString('itest: the sample read failed', (string) ($readError['db_error'] ?? ''));
    }

    public function testAFailedCopyLogsTheDatabaseErrorAndMovesNothing(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $ids  = $this->agedRows(2);

        $wpdb->failQueriesMatching  = '/^\s*INSERT IGNORE INTO/i';
        $wpdb->injectedErrorMessage = 'itest: the copy failed';
        try {
            $copied = $this->repo->archiveBatch(10);
        } finally {
            $hits = $wpdb->injectedFailures;
            $wpdb->clearFaultInjection();
        }

        self::assertSame(1, $hits, 'precondition: the archive copy was the statement that failed');
        self::assertSame(0, $copied);
        self::assertSame($ids, $this->idsIn(self::$activity, $ids), 'no live row is lost');
        self::assertSame([], $this->idsIn(self::$archive, $ids));
        self::assertStringContainsString(
            'itest: the copy failed',
            (string) ($this->failureError()['error'] ?? ''),
            'the log carries the database error, read before the rollback cleared it'
        );
    }

    public function testADeadlockIsRetriedAndEveryRowMovesOnce(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $ids  = $this->agedRows(3);

        $wpdb->failQueriesMatching  = '/^\s*DELETE l FROM/i';
        $wpdb->injectedErrorMessage = 'Deadlock found when trying to get lock; try restarting transaction';
        $wpdb->failQueriesLimit     = 1;
        try {
            $copied = $this->repo->archiveBatch(10);
        } finally {
            $hits = $wpdb->injectedFailures;
            $wpdb->clearFaultInjection();
        }

        self::assertSame(1, $hits, 'precondition: the first delete hit the deadlock');
        self::assertSame(3, $copied, 'the retry copied the batch again, after the rollback undid the first copy');
        self::assertSame([], $this->idsIn(self::$activity, $ids), 'every row left the live table');
        self::assertSame($ids, $this->idsIn(self::$archive, $ids), 'and is in the archive');
        self::assertNull($this->failureError(), 'a retried deadlock is not a failed run');
    }

    public function testRowsYoungerThanNinetyDaysAreNotTouched(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            'INSERT INTO `' . self::$activity . '` (user_id, action, target_type, target_id, ip_address, created_at, meta)
             VALUES (1, %s, %s, 1, NULL, DATE_SUB(NOW(), INTERVAL 10 DAY), NULL)',
            self::ACTION,
            'itest'
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        self::assertSame(0, $this->repo->archiveBatch(10));
        self::assertSame([$id], $this->idsIn(self::$activity, [$id]));
        self::assertSame([], $this->idsIn(self::$archive, [$id]));
    }

    // ---------------------------------------------------------------

    /**
     * Insert $n live rows past the 90-day boundary, in id order.
     *
     * - The dates run the OTHER way: the higher the id, the older the row
     *   (200 days, 201, …). A batch picked by date instead of by id would
     *   take different rows than the tests expect.
     * - Each row has a real binary IP in the VARBINARY(16) column, IPv4 for
     *   even rows and IPv6 for odd ones (documentation ranges), and meta.
     *   Every third row has NULL in both instead, so a match without `<=>`
     *   would keep it.
     *
     * @return list<int>
     */
    private function agedRows(int $n): array
    {
        $wpdb = $GLOBALS['wpdb'];
        $ids  = [];
        for ($i = 0; $i < $n; $i++) {
            if ($i % 3 === 2) {
                $wpdb->query($wpdb->prepare(
                    'INSERT INTO `' . self::$activity . '` (user_id, action, target_type, target_id, ip_address, created_at, meta)
                     VALUES (1, %s, %s, %d, NULL, DATE_SUB(NOW(), INTERVAL %d DAY), NULL)',
                    self::ACTION,
                    'itest',
                    $i + 1,
                    200 + $i
                ));
            } else {
                $wpdb->query($wpdb->prepare(
                    'INSERT INTO `' . self::$activity . '` (user_id, action, target_type, target_id, ip_address, created_at, meta)
                     VALUES (1, %s, %s, %d, UNHEX(%s), DATE_SUB(NOW(), INTERVAL %d DAY), %s)',
                    self::ACTION,
                    'itest',
                    $i + 1,
                    self::hexIp($i % 2 === 0 ? '192.0.2.' . ($i + 1) : '2001:db8::' . dechex($i + 1)),
                    200 + $i,
                    '{"n":' . ($i + 1) . '}'
                ));
            }
            $id = (int) $wpdb->insert_id;
            self::assertGreaterThan(0, $id, 'precondition: the fixture row was inserted');
            $ids[] = $id;
        }
        return $ids;
    }

    /** @param list<int> $ids */
    private function copyToArchive(array $ids): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach ($ids as $id) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO `' . self::$archive . '` (id, user_id, action, target_type, target_id, ip_address, created_at, meta)
                 SELECT id, user_id, action, target_type, target_id, ip_address, created_at, meta
                 FROM `' . self::$activity . '` WHERE id = %d',
                $id
            ));
        }
        self::assertSame($ids, $this->idsIn(self::$archive, $ids), 'precondition: the rows are in the archive');
    }

    /**
     * The given ids present in $table, ascending.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function idsIn(string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $wpdb = $GLOBALS['wpdb'];
        $in   = implode(',', array_map('intval', $ids));
        $col  = $wpdb->get_col('SELECT id FROM `' . $table . '` WHERE id IN (' . $in . ') ORDER BY id ASC');

        return array_values(array_map('intval', (array) $col));
    }

    /**
     * The context of the last line logged at $level with $message, or null.
     *
     * @return array<string, mixed>|null
     */
    private function context(string $level, string $message): ?array
    {
        $found = null;
        foreach (Logger::$lines as $line) {
            if ($line['level'] === $level && $line['message'] === $message) {
                $found = $line['context'];
            }
        }
        return $found;
    }

    /** @return array<string, mixed>|null */
    private function keptWarning(): ?array
    {
        return $this->context('warning', '[bcc-trust] audit archive: some rows of the batch stay in the live table (no matching archive copy)');
    }

    /** @return array<string, mixed>|null */
    private function failureError(): ?array
    {
        return $this->context('error', '[bcc-trust] audit archive batch failed; rolled back, nothing deleted');
    }

    /** An IP address as the hex of its binary form, for UNHEX(). */
    private static function hexIp(string $ip): string
    {
        $binary = inet_pton($ip);
        self::assertIsString($binary, 'precondition: a valid IP');

        return bin2hex($binary);
    }
}
