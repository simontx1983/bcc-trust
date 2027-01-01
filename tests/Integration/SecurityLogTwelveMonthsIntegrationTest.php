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
 * Security log rows are deleted for good once they are 12 months old; records
 * of staff, page owners, votes and disputes stay without their address. That
 * holds for the archive and the live table, runs in bounded batches, and a
 * statement that failed never looks like "nothing to do". Against a real database (MySQL, and MariaDB
 * through the `mariadb` group).
 */
#[Group('integration')]
#[Group('mariadb')]
final class SecurityLogTwelveMonthsIntegrationTest extends TestCase
{
    private const ACTION  = 'itest_twelve_months';
    private const FAILED  = '[bcc-trust] audit log: a retention step failed';
    private const MORE    = '[bcc-trust] audit log: the daily limit of a retention step is used up; the next run goes on';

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
                 WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY) AND target_type <> 'itest'"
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
            $wpdb->query('DELETE FROM `' . $table . "` WHERE target_type = 'itest'");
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

        self::assertSame(2, $this->repo->applyRetention());
        self::assertSame([$near, $new], $this->ids($table), 'one hour short of 12 months stays');
        self::assertNotContains($old, $this->ids($table));
        self::assertNotContains($just, $this->ids($table));
        self::assertSame([], Logger::$lines, 'a normal run writes nothing');
    }

    #[DataProvider('bothTables')]
    public function testRecordsOfStaffPagesVotesAndDisputesStayWithoutTheirAddress(string $table): void
    {
        $kept = ['admin_suspend', 'admin_an_action_of_tomorrow', ...AuditLogRepository::KEPT_ACTIONS];
        $gone = ['admin_whitelist_add', 'admin_whitelist_remove', 'adminXsuspend', 'wallet_linked', 'account_deleted', 'an_action_nobody_listed'];
        foreach ([...$kept, ...$gone] as $action) {
            $this->row($table, 'INTERVAL 13 MONTH', null, null, $action);
        }

        self::assertSame(count($gone) + count($kept), $this->repo->applyRetention(), 'deleted, and emptied');
        self::assertSame(array_fill_keys($kept, null), $this->addresses($table));
        self::assertSame(0, $this->repo->applyRetention(), 'a second run finds nothing to do');
    }

    #[DataProvider('bothTables')]
    public function testAYoungerRecordKeepsItsAddress(string $table): void
    {
        $this->row($table, 'INTERVAL 12 MONTH', 'INTERVAL -1 HOUR', null, 'admin_suspend');

        self::assertSame(0, $this->repo->applyRetention());
        self::assertSame(['admin_suspend' => 'CB007107'], $this->addresses($table));
    }

    /** The rows that stay lie at the old end of the table, so each run reads past them. */
    public function testRowsThatStayDontHoldUpTheDeletion(): void
    {
        $archive = TableRegistry::activityArchive();
        for ($i = 0; $i < 5; $i++) {
            $this->row($archive, 'INTERVAL 20 MONTH', null, null, 'admin_suspend');
        }
        $this->row($archive, 'INTERVAL 13 MONTH');

        self::assertSame(1 + 2, $this->repo->applyRetention(2, 1), 'the ordinary row, and the first two addresses');
        self::assertCount(5, $this->ids($archive));
        self::assertSame('empty address', $this->logged('warning', self::MORE)['step'] ?? null);
        self::assertSame(3, $this->repo->applyRetention(2, 2), 'the next run goes on');
    }

    /** archiveBatch() deletes a live row only when the archive holds the same row, address included. */
    public function testARecordThatIsInBothTablesStillLeavesTheLiveTable(): void
    {
        [$archive, $live] = [TableRegistry::activityArchive(), TableRegistry::activity()];
        foreach ([$archive, $live] as $table) {
            $GLOBALS['wpdb']->query(
                "INSERT INTO `{$table}` (id, user_id, action, target_type, target_id, ip_address, created_at, meta)
                 VALUES (900001, 1, 'admin_suspend', 'itest', 1, UNHEX('CB007107'), '2020-01-01 00:00:00', NULL)"
            );
        }

        Plugin::instance()->cronService()->dailyCleanup();

        self::assertSame(['admin_suspend' => null], $this->addresses($archive));
        self::assertSame([], $this->ids($live));
    }

    public function testNothingOldIsZeroAndNotAFailure(): void
    {
        self::assertSame(0, $this->repo->applyRetention());
        self::assertSame([], Logger::$lines);
    }

    public function testARunStopsAtItsLimitTakesTheOldestFirstAndSaysThatMoreIsLeft(): void
    {
        $archive = TableRegistry::activityArchive();
        $ids     = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->row($archive, 'INTERVAL ' . (14 + $i) . ' MONTH'); // the higher the id, the older
        }

        self::assertSame(4 + 1, $this->repo->applyRetention(2, 2), 'two batches of two, and the address of the row that is left');
        self::assertSame([$ids[0]], $this->ids($archive), 'the youngest of them is left');
        self::assertSame([self::ACTION => null], $this->addresses($archive), 'without its address');
        self::assertSame($archive, $this->logged('warning', self::MORE)['table'] ?? null);

        Logger::reset();
        self::assertSame(1, $this->repo->applyRetention(2, 2), 'the next run goes on');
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
    public function testAFailedAddressStepIsReportedAndTheOtherTableIsStillSwept(string $failing, string $other): void
    {
        $this->row($failing, 'INTERVAL 13 MONTH', null, null, 'admin_suspend');
        $this->row($other, 'INTERVAL 13 MONTH', null, null, 'admin_suspend');

        self::assertNull($this->withFailing('UPDATE ' . $failing . ' SET ip_address', fn () => $this->repo->applyRetention()));
        self::assertSame(['admin_suspend' => 'CB007107'], $this->addresses($failing));
        self::assertSame(['admin_suspend' => null], $this->addresses($other));
        self::assertSame('empty address', $this->logged('error', self::FAILED)['step'] ?? null);
    }

    #[DataProvider('oneTableFails')]
    public function testAFailedDeleteIsReportedAndTheOtherTableIsStillSwept(string $failing, string $other): void
    {
        $kept = $this->row($failing, 'INTERVAL 13 MONTH');
        $this->row($other, 'INTERVAL 13 MONTH');

        $deleted = $this->withFailing('DELETE FROM ' . $failing . ' WHERE created_at', fn () => $this->repo->applyRetention());

        self::assertNull($deleted, 'a failed run is not "0 rows"');
        self::assertSame([$kept], $this->ids($failing));
        self::assertSame([], $this->ids($other));
        $error = $this->logged('error', self::FAILED);
        self::assertSame($failing, $error['table'] ?? null);
        self::assertSame('itest: the statement failed', $error['db_error'] ?? null);
    }

    #[DataProvider('bothTables')]
    public function testBothStepsUseTheDateIndex(string $table): void
    {
        // With next to no rows a database reads the whole table, index or not.
        // The young rows need an address: if only the old row had one, the
        // address index would promise one row too, and either could win.
        $wpdb   = $GLOBALS['wpdb'];
        $values = implode(',', array_map(
            static fn (int $i): string => sprintf("(0, '%s', 'itest', UNHEX('%08X'), UTC_TIMESTAMP())", self::ACTION, 0x0A000000 + $i),
            range(1, 1000)
        ));
        self::assertSame(1000, $wpdb->query("INSERT INTO `{$table}` (user_id, action, target_type, ip_address, created_at) VALUES {$values}"));
        $this->row($table, 'INTERVAL 13 MONTH');
        $wpdb->query("ANALYZE TABLE `{$table}`");

        $statements = $this->statementsOn($table);
        self::assertCount(2, $statements, 'precondition: the delete and the address step');
        foreach ($statements as $statement) {
            $plan = $wpdb->get_row('EXPLAIN ' . $statement);
            self::assertContains($plan->key ?? null, ['idx_created', 'idx_archive_created'], $statement);
            self::assertStringNotContainsString('filesort', (string) ($plan->Extra ?? ''));
        }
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

        $this->withFailing('DELETE FROM ' . $archive . ' WHERE created_at', static fn () => Plugin::instance()->cronService()->dailyCleanup());

        self::assertNotNull($this->logged('error', self::FAILED));
        self::assertEqualsCanonicalizing([$kept, $archived], $this->ids($archive), 'the archive step still ran');
    }

    // ---------------------------------------------------------------

    /** Insert one row that is $age old, plus $extra, dated in UTC as AuditLogger does; returns its id. */
    private function row(string $table, string $age, ?string $extra = null, ?int $id = null, string $action = self::ACTION): int
    {
        $wpdb = $GLOBALS['wpdb'];
        $date = "DATE_SUB(UTC_TIMESTAMP(), {$age})";
        if ($extra !== null) {
            $date = "DATE_SUB({$date}, {$extra})";
        }
        $wpdb->query(
            'INSERT INTO `' . $table . '` (id, user_id, action, target_type, target_id, ip_address, created_at, meta)
             VALUES (' . ($id ?? 'NULL') . ", 1, '{$action}', 'itest', 1, UNHEX('CB007107'), {$date}, NULL)"
        );
        $new = $id ?? (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $new, 'precondition: the row was inserted');

        return $new;
    }

    /** @return array<string, string|null> action => stored address (hex), of this test's rows in $table */
    private function addresses(string $table): array
    {
        $rows = $GLOBALS['wpdb']->get_results("SELECT action, HEX(ip_address) AS ip FROM `{$table}` WHERE target_type = 'itest' ORDER BY id ASC");

        return array_column((array) $rows, 'ip', 'action');
    }

    /** @return list<int> this test's rows in $table, ascending */
    private function ids(string $table): array
    {
        $col = $GLOBALS['wpdb']->get_col('SELECT id FROM `' . $table . "` WHERE target_type = 'itest' ORDER BY id ASC");

        return array_values(array_map('intval', (array) $col));
    }

    /** @return list<string> what one run sends to $table */
    private function statementsOn(string $table): array
    {
        $real = $GLOBALS['wpdb'];
        $spy  = new class ($real) {
            /** @var list<string> */
            public array $seen = [];

            public function __construct(private readonly MysqliWpdb $real)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->real->{$name};
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                if ($name === 'query') {
                    $this->seen[] = (string) $args[0];
                }

                return $this->real->{$name}(...$args);
            }
        };
        $GLOBALS['wpdb'] = $spy;
        try {
            $this->repo->applyRetention();
        } finally {
            $GLOBALS['wpdb'] = $real;
        }

        return array_values(array_filter($spy->seen, static fn (string $sql): bool => preg_match('/^(DELETE FROM|UPDATE) ' . $table . ' /', $sql) === 1));
    }

    /** @param callable(): mixed $run */
    private function withFailing(string $statement, callable $run): mixed
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->failQueriesMatching  = '/^\s*' . preg_quote($statement, '/') . '/i';
        $wpdb->injectedErrorMessage = 'itest: the statement failed';
        try {
            return $run();
        } finally {
            $hits = $wpdb->injectedFailures;
            $wpdb->clearFaultInjection();
            self::assertSame(1, $hits, 'precondition: exactly that statement failed');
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
