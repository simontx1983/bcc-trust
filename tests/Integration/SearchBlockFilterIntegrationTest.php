<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\UserSyncRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * Members who blocked each other don't appear in each other's searches:
 * the clause a member search carries, over real rows on both engines. It
 * works inside the statement, so a page is full while there is more and the
 * total counts exactly the members listed.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(UserSyncRepository::class)]
final class SearchBlockFilterIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const ANA   = 979501; // blocked BEN
    private const BEN   = 979502;
    private const CARLA = 979503; // no block at all
    private const DEREK = 979504; // blocked ANA
    private const EVERYONE = [self::ANA, self::BEN, self::CARLA, self::DEREK];

    protected function setUp(): void
    {
        global $wpdb;

        $this->ensurePeepSoBlocksTable();
        $this->clean();
        foreach (self::EVERYONE as $id) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => 'u' . $id]), $wpdb->last_error);
        }
        $this->seedBlock(self::ANA, self::BEN);
        $this->seedBlock(self::DEREK, self::ANA);
    }

    protected function tearDown(): void
    {
        $this->clean();
        $this->removePeepSoBlocksTable();
    }

    /** @return iterable<string, array{int, list<int>}> */
    public static function readers(): iterable
    {
        yield 'a block of their own and one against them' => [self::ANA, [self::ANA, self::CARLA]];
        yield 'one against them'                          => [self::BEN, [self::BEN, self::CARLA, self::DEREK]];
        yield 'one of their own'                          => [self::DEREK, [self::BEN, self::CARLA, self::DEREK]];
        yield 'no block'                                  => [self::CARLA, self::EVERYONE];
    }

    /** @param list<int> $expected */
    #[DataProvider('readers')]
    public function testAReaderFindsEverybodyWithoutABlockBetweenThem(int $reader, array $expected): void
    {
        self::assertSame($expected, $this->found($reader, 10));
        self::assertSame(count($expected), $this->total($reader));
    }

    public function testAPageIsFullWhileThereIsMore(): void
    {
        self::assertSame([self::BEN, self::CARLA], $this->found(self::DEREK, 2));
    }

    public function testASignedOutReaderGetsNoClause(): void
    {
        self::assertSame('', UserSyncRepository::withoutBlockedSqlForUserQuery(0));
    }

    /** @return list<int> */
    private function found(int $reader, int $limit): array
    {
        global $wpdb;

        $ids = $wpdb->get_col("SELECT {$wpdb->users}.ID " . $this->statement($reader) . " ORDER BY {$wpdb->users}.ID LIMIT {$limit}");
        self::assertSame('', (string) $wpdb->last_error);

        return array_map('intval', $ids);
    }

    private function total(int $reader): int
    {
        global $wpdb;

        return (int) $wpdb->get_var('SELECT COUNT(*) ' . $this->statement($reader));
    }

    private function statement(int $reader): string
    {
        global $wpdb;

        return "FROM {$wpdb->users} WHERE {$wpdb->users}.ID IN (" . implode(',', self::EVERYONE) . ') AND '
            . UserSyncRepository::withoutBlockedSqlForUserQuery($reader);
    }

    private function clean(): void
    {
        global $wpdb;

        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID IN (" . implode(',', self::EVERYONE) . ')');
    }
}
