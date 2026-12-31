<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use mysqli;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * What one test leaves in the database must not reach the next process: the
 * master copy puts it right, or says that the database has to be built anew.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversNothing]
final class PreparedDatabaseIntegrationTest extends TestCase
{
    private const TOKEN = 'BCC_TEST_DB_PREPARED';

    private string $name;
    private mysqli $db;

    /** @var array<string, array{definition: string, content: string}> */
    private array $afterSetUp;

    protected function setUp(): void
    {
        $this->name = getenv('BCC_TEST_DB_NAME') ?: 'bcc_test';
        $this->db   = new mysqli(...self::server());
        $this->db->select_db($this->name);
        self::assertTrue($this->restore(), 'no master copy to start from');
        $this->afterSetUp = PreparedDatabase::state($this->db, $this->name);
        self::assertNotSame('0', $this->afterSetUp['wp_bcc_chains']['content'], 'the set-up fills this table');
    }

    protected function tearDown(): void
    {
        foreach (['DROP TRIGGER IF EXISTS left_behind', 'DROP PROCEDURE IF EXISTS left_behind', 'DROP VIEW IF EXISTS left_behind'] as $sql) {
            $this->db->query($sql);
        }
        $this->restore();
        $this->db->close();
    }

    /** @return array<string, array{string, list<string>}> */
    public static function leftovers(): array
    {
        $option = "INSERT INTO wp_options (option_name, option_value) VALUES ('left_behind', '1')";

        return [
            'a row'                        => ['wp_options', [$option]],
            'a used-up number, row gone'   => ['wp_options', [$option, "DELETE FROM wp_options WHERE option_name = 'left_behind'"]],
            'a changed row'                => ['wp_bcc_chains', ["UPDATE wp_bcc_chains SET name = CONCAT(name, ' x') LIMIT 1"]],
            'rows gone'                    => ['wp_bcc_chains', ['TRUNCATE TABLE wp_bcc_chains']],
            'a column'                     => ['wp_options', ['ALTER TABLE wp_options ADD COLUMN left_behind INT NULL']],
            'a missing key'                => ['wp_options', ['ALTER TABLE wp_options DROP INDEX option_name']],
            'a missing table'              => ['wp_options', ['DROP TABLE wp_options']],
            'a table of its own, with row' => ['left_behind', ['CREATE TABLE left_behind (id INT)', 'INSERT INTO left_behind VALUES (1)']],
        ];
    }

    /** @param list<string> $statements */
    #[DataProvider('leftovers')]
    public function testALeftoverIsGoneAfterwards(string $table, array $statements): void
    {
        $this->leave($statements);
        self::assertNotSame(
            $this->afterSetUp[$table] ?? null,
            PreparedDatabase::state($this->db, $this->name)[$table] ?? null,
            'the leftover is really there first'
        );

        self::assertTrue($this->restore());

        self::assertSame($this->afterSetUp, PreparedDatabase::state($this->db, $this->name));
    }

    /** @return array<string, array{string}> */
    public static function thingsBesideTables(): array
    {
        return [
            'a trigger'   => ['CREATE TRIGGER left_behind BEFORE INSERT ON wp_options FOR EACH ROW SET @left_behind = 1'],
            'a procedure' => ['CREATE PROCEDURE left_behind() SELECT 1'],
            'a view'      => ['CREATE VIEW left_behind AS SELECT 1 AS one'],
        ];
    }

    #[DataProvider('thingsBesideTables')]
    public function testAnythingBesideTablesMeansBuildingAnew(string $statement): void
    {
        $this->leave([$statement]);

        self::assertFalse($this->restore());
    }

    public function testAMasterOfAnotherRunIsNotUsed(): void
    {
        $token = (string) getenv(self::TOKEN);
        try {
            putenv(self::TOKEN . '=' . str_repeat('0', 32));
            self::assertFalse($this->restore());

            putenv(self::TOKEN);
            self::assertFalse($this->restore());
        } finally {
            putenv(self::TOKEN . '=' . $token);
        }
    }

    /** @param list<string> $statements */
    private function leave(array $statements): void
    {
        foreach ($statements as $sql) {
            self::assertTrue($this->db->query($sql), $sql . ': ' . $this->db->error);
        }
    }

    /** As a new process does it, over a connection of its own. */
    private function restore(): bool
    {
        $connection = new PreparedConnection(...self::server());
        try {
            return PreparedDatabase::restore($connection, $this->name);
        } finally {
            $connection->close();
        }
    }

    /** @return array{string, string, string, string, int} */
    private static function server(): array
    {
        return [
            getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            '',
            (int) (getenv('BCC_TEST_DB_PORT') ?: 10005),
        ];
    }
}
