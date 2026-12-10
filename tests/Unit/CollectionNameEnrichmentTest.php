<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit {
    use BCC\Trust\Onchain\Repositories\CollectionRepository;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RequiresPhpExtension;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /** Runs the real repository's SQL against an in-memory database, never the site DB. */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    #[RequiresPhpExtension('pdo_sqlite')]
    final class CollectionNameEnrichmentTest extends TestCase
    {
        protected function setUp(): void
        {
            require_once __DIR__ . '/../Stubs/collection-name-enrichment-stubs.php';
        }

        public static function storedNames(): array
        {
            return [
                'null' => [null, 'Entered name'],
                'empty' => ['', 'Entered name'],
                'spaces' => ['   ', 'Entered name'],
                'existing' => ['Original name', 'Original name'],
            ];
        }

        #[DataProvider('storedNames')]
        public function testMissingNamesCanBeFilledAndEstablishedNamesStay(?string $stored, string $expected): void
        {
            $database = new \PDO('sqlite::memory:');
            $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $database->exec('CREATE TABLE wp_bcc_onchain_collections (id INTEGER PRIMARY KEY, collection_name TEXT, fetched_at TEXT)');
            $database->prepare('INSERT INTO wp_bcc_onchain_collections (id, collection_name) VALUES (1, ?)')->execute([$stored]);
            global $wpdb;
            $wpdb = new class($database) {
                public function __construct(private \PDO $database) {}
                public function prepare(string $sql, array $values): string
                {
                    $next = 0;
                    return preg_replace_callback('/%[sd]/', function (array $match) use ($values, &$next): string {
                        $value = $values[$next++];
                        return $match[0] === '%d' ? (string) (int) $value : $this->database->quote((string) $value);
                    }, $sql);
                }
                public function query(string $sql): int|false { return $this->database->exec($sql); }
            };

            self::assertTrue(CollectionRepository::applyEnrichment(1, ['collection_name' => 'Entered name']));
            self::assertSame($expected, $database->query('SELECT collection_name FROM wp_bcc_onchain_collections WHERE id = 1')->fetchColumn());
        }
    }
}
