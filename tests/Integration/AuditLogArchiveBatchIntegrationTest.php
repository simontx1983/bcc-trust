<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\AuditLogRepository;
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
 *     must stay).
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

        $wpdb->failQueriesMatching = '/^\s*DELETE l FROM/i';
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
        self::assertTrue($this->logged('error', '[bcc-trust] audit archive batch failed; rolled back, nothing deleted'));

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
        self::assertTrue($this->logged('warning', '[bcc-trust] audit archive: some rows of the batch stay in the live table (no matching archive copy)'));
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
     * Insert $n live rows aged 200 days, in id order.
     *
     * @return list<int>
     */
    private function agedRows(int $n): array
    {
        $wpdb = $GLOBALS['wpdb'];
        $ids  = [];
        for ($i = 0; $i < $n; $i++) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO `' . self::$activity . '` (user_id, action, target_type, target_id, ip_address, created_at, meta)
                 VALUES (1, %s, %s, %d, NULL, DATE_SUB(NOW(), INTERVAL 200 DAY), NULL)',
                self::ACTION,
                'itest',
                $i + 1
            ));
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

    private function logged(string $level, string $message): bool
    {
        foreach (Logger::$lines as $line) {
            if ($line['level'] === $level && $line['message'] === $message) {
                return true;
            }
        }
        return false;
    }
}
