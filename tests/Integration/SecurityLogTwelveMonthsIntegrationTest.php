<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\AuditLogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Security log rows are deleted for good once they are 12 months old, in the
 * archive and in the live table, in bounded batches, and a delete that failed
 * never looks like "nothing to do". Against a real database (MySQL, and MariaDB
 * through the `mariadb` group).
 */
#[Group('integration')]
#[Group('mariadb')]
final class SecurityLogTwelveMonthsIntegrationTest extends TestCase
{
    private const ACTION  = 'itest_twelve_months';
    private const FAILED  = '[bcc-trust] audit log: deleting expired rows failed';
    private const MORE    = '[bcc-trust] audit log: the daily limit for expired rows is used up; the next run goes on';

    private AuditLogRepository $repo;
    private string $sessionZone = '';

    protected function setUp(): void
    {
        $this->repo = new AuditLogRepository();
        Logger::reset();
        $this->sessionZone = (string) $GLOBALS['wpdb']->get_var('SELECT @@session.time_zone');
        foreach (self::bothTables() as [$table]) {
            $foreign = (int) $GLOBALS['wpdb']->get_var(
                'SELECT COUNT(*) FROM `' . $table . "`
                 WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY) AND action NOT LIKE 'itest\\_%'"
            );
            self::assertSame(0, $foreign, 'precondition: no aged rows besides this test\'s own');
        }
    }

    protected function tearDown(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $wpdb->query($wpdb->prepare('SET time_zone = %s', $this->sessionZone));
        foreach (self::bothTables() as [$table]) {
            $wpdb->query('DELETE FROM `' . $table . "` WHERE action LIKE 'itest\\_%'");
        }
    }

    /** @return array<string, array{string}> */
    public static function bothTables(): array
    {
        return ['archive' => [TableRegistry::activityArchive()], 'live table' => [TableRegistry::activity()]];
    }

    /** @return array<string, array{string, string}> */
    public static function tablesAndSessionZones(): array
    {
        $cases = [];
        foreach (self::bothTables() as $name => [$table]) {
            foreach (['+00:00', '+10:00', '-10:00'] as $zone) {
                $cases["{$name}, database at {$zone}"] = [$table, $zone];
            }
        }

        return $cases;
    }

    /** The rows are dated in UTC, so the zone of the database session must not decide. */
    #[DataProvider('tablesAndSessionZones')]
    public function testOnlyRowsPastTwelveMonthsGo(string $table, string $zone): void
    {
        $GLOBALS['wpdb']->query("SET time_zone = '{$zone}'");
        $old  = $this->row($table, 'INTERVAL 13 MONTH');
        $just = $this->row($table, 'INTERVAL 12 MONTH', 'INTERVAL 1 HOUR');
        $near = $this->row($table, 'INTERVAL 12 MONTH', 'INTERVAL -1 HOUR');
        $new  = $this->row($table, 'INTERVAL 1 DAY');

        self::assertSame(2, $this->repo->deleteExpired());
        self::assertSame([$near, $new], $this->ids($table), 'one hour short of 12 months stays');
        self::assertNotContains($old, $this->ids($table));
        self::assertNotContains($just, $this->ids($table));
        self::assertSame([], Logger::$lines, 'a normal run writes nothing');
    }

    public function testNothingOldIsZeroAndNotAFailure(): void
    {
        self::assertSame(0, $this->repo->deleteExpired());
        self::assertSame([], Logger::$lines);
    }

    public function testARunStopsAtItsLimitTakesTheOldestFirstAndSaysThatMoreIsLeft(): void
    {
        $archive = TableRegistry::activityArchive();
        $ids     = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->row($archive, 'INTERVAL ' . (14 + $i) . ' MONTH'); // the higher the id, the older
        }

        self::assertSame(4, $this->repo->deleteExpired(2, 2), 'two batches of two');
        self::assertSame([$ids[0]], $this->ids($archive), 'the youngest of them is left');
        self::assertSame($archive, $this->logged('warning', self::MORE)['table'] ?? null);

        Logger::reset();
        self::assertSame(1, $this->repo->deleteExpired(2, 2), 'the next run goes on');
        self::assertSame([], $this->ids($archive));
        self::assertNull($this->logged('warning', self::MORE));
    }

    /** @return array<string, array{string, string}> */
    public static function oneTableFails(): array
    {
        [$archive, $live] = [TableRegistry::activityArchive(), TableRegistry::activity()];

        return ['the archive' => [$archive, $live], 'the live table' => [$live, $archive]];
    }

    #[DataProvider('oneTableFails')]
    public function testAFailedDeleteIsReportedAndTheOtherTableIsStillSwept(string $failing, string $other): void
    {
        $kept = $this->row($failing, 'INTERVAL 13 MONTH');
        $this->row($other, 'INTERVAL 13 MONTH');

        $deleted = $this->withFailingDelete($failing, fn () => $this->repo->deleteExpired());

        self::assertNull($deleted, 'a failed run is not "0 rows"');
        self::assertSame([$kept], $this->ids($failing));
        self::assertSame([], $this->ids($other));
        $error = $this->logged('error', self::FAILED);
        self::assertSame($failing, $error['table'] ?? null);
        self::assertSame('itest: the delete failed', $error['db_error'] ?? null);
    }

    #[DataProvider('bothTables')]
    public function testTheDeleteUsesADateIndex(string $table): void
    {
        $plan = $GLOBALS['wpdb']->get_row(
            'EXPLAIN DELETE FROM `' . $table . '`
              WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 12 MONTH) ORDER BY created_at ASC LIMIT 5000'
        );

        self::assertContains($plan->key ?? null, ['idx_created', 'idx_archive_created']);
        self::assertStringNotContainsString('filesort', (string) ($plan->Extra ?? ''));
    }

    public function testTheDailyCleanUpDeletesThemAndStillArchives(): void
    {
        [$archive, $live] = [TableRegistry::activityArchive(), TableRegistry::activity()];
        $this->row($archive, 'INTERVAL 13 MONTH');
        $this->row($live, 'INTERVAL 13 MONTH');
        $archived = $this->row($live, 'INTERVAL 200 DAY');

        Plugin::instance()->cronService()->dailyCleanup();

        self::assertSame([$archived], $this->ids($archive), 'the old rows are gone, the younger one is archived');
        self::assertSame([], $this->ids($live));
    }

    public function testAFailedDeletionDoesNotStopTheDailyCleanUp(): void
    {
        [$archive, $live] = [TableRegistry::activityArchive(), TableRegistry::activity()];
        $kept     = $this->row($archive, 'INTERVAL 13 MONTH');
        $archived = $this->row($live, 'INTERVAL 200 DAY', null, 900000);

        $this->withFailingDelete($archive, static fn () => Plugin::instance()->cronService()->dailyCleanup());

        self::assertNotNull($this->logged('error', self::FAILED));
        self::assertEqualsCanonicalizing([$kept, $archived], $this->ids($archive), 'the archive step still ran');
    }

    // ---------------------------------------------------------------

    /** Insert one row that is $age old, plus $extra, dated in UTC as AuditLogger does; returns its id. */
    private function row(string $table, string $age, ?string $extra = null, ?int $id = null): int
    {
        $wpdb = $GLOBALS['wpdb'];
        $date = "DATE_SUB(UTC_TIMESTAMP(), {$age})";
        if ($extra !== null) {
            $date = "DATE_SUB({$date}, {$extra})";
        }
        $wpdb->query(
            'INSERT INTO `' . $table . '` (id, user_id, action, target_type, target_id, ip_address, created_at, meta)
             VALUES (' . ($id ?? 'NULL') . ", 1, '" . self::ACTION . "', 'itest', 1, UNHEX('CB007107'), {$date}, NULL)"
        );
        $new = $id ?? (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $new, 'precondition: the row was inserted');

        return $new;
    }

    /** @return list<int> this test's rows in $table, ascending */
    private function ids(string $table): array
    {
        $col = $GLOBALS['wpdb']->get_col('SELECT id FROM `' . $table . "` WHERE action = '" . self::ACTION . "' ORDER BY id ASC");

        return array_values(array_map('intval', (array) $col));
    }

    /** @param callable(): mixed $run */
    private function withFailingDelete(string $table, callable $run): mixed
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->failQueriesMatching  = '/^\s*DELETE FROM ' . preg_quote($table, '/') . '\s+WHERE created_at/i';
        $wpdb->injectedErrorMessage = 'itest: the delete failed';
        try {
            return $run();
        } finally {
            $hits = $wpdb->injectedFailures;
            $wpdb->clearFaultInjection();
            self::assertSame(1, $hits, 'precondition: exactly that delete failed');
        }
    }

    /** @return array<string, mixed>|null the context of the last such line */
    private function logged(string $level, string $message): ?array
    {
        $found = null;
        foreach (Logger::$lines as $line) {
            if ($line['level'] === $level && $line['message'] === $message) {
                $found = $line['context'];
            }
        }

        return $found;
    }
}
