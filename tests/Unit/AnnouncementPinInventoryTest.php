<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Executes the actual repository with explicit raw-driver responses. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementPinInventoryTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/announcement-read-probe-stubs.php';
        $GLOBALS['wpdb'] = new \AnnouncementReadProbeDb();
    }

    public function testFailedFreshQueryCannotReuseAnEarlierInventory(): void
    {
        $GLOBALS['wpdb']->readable = false;
        $GLOBALS['wpdb']->last_result = [self::row()];
        $this->expectException(RepositoryException::class);
        $this->repo()->pinnedIdsFor(10);
    }

    public function testConfirmedEmptyInventoryRemainsEmpty(): void
    {
        self::assertSame([], $this->repo()->pinnedIdsFor(10));
        self::assertSame(1, $GLOBALS['wpdb']->queries);
        self::assertStringContainsString('LIMIT 51', $GLOBALS['wpdb']->sql);
    }

    public function testMalformedDriverCollectionIsNotAnEmptyInventory(): void
    {
        $GLOBALS['wpdb']->rows = null;
        $this->expectException(RepositoryException::class);
        $this->repo()->pinnedIdsFor(10);
    }

    public function testNamedDriverIdentityAndBindingsAreProvedBeforeDeduplication(): void
    {
        $GLOBALS['wpdb']->rows = [self::row(), self::row(), self::row(81)];
        self::assertSame([80, 81], $this->repo()->pinnedIdsFor(10));
        self::assertStringContainsString('p.post_parent', $GLOBALS['wpdb']->sql);
        self::assertStringContainsString('p.post_type', $GLOBALS['wpdb']->sql);
        self::assertSame(['bcc_announcement', 10, AnnouncementRepository::META_PINNED_AT], $GLOBALS['wpdb']->parameters);
    }

    #[DataProvider('untrustedInventoryRows')]
    public function testMalformedOrForeignRawInventoryIsUnavailable(mixed $row): void
    {
        $GLOBALS['wpdb']->rows = [$row];
        $this->expectException(RepositoryException::class);
        $this->repo()->pinnedIdsFor(10);
    }

    public static function untrustedInventoryRows(): array
    {
        $rows = [];
        foreach (['ID' => [null, 0, -1, '1e2', '01', ' 1', '9223372036854775808'],
            'post_parent' => [null, 11, '10.0'], 'post_type' => [null, 'post', ['unexpected']]] as $field => $values) {
            foreach ($values as $value) {
                $row = self::row();
                $row->{$field} = $value;
                $rows[] = [$row];
            }
        }
        $missing = self::row();
        unset($missing->post_parent);
        return array_merge($rows, [[$missing], [null], [['unexpected']]]);
    }

    public function testFullRawBoundIsCheckedBeforeDuplicateIdsAreCollapsed(): void
    {
        $GLOBALS['wpdb']->rows = array_fill(0, 50, self::row());
        self::assertSame([80], $this->repo()->pinnedIdsFor(10));
        $GLOBALS['wpdb']->rows[] = self::row();
        $this->expectException(RepositoryException::class);
        $this->repo()->pinnedIdsFor(10);
    }

    public function testInvalidPageStillPerformsNoRead(): void
    {
        self::assertSame([], $this->repo()->pinnedIdsFor(0));
        self::assertSame(0, $GLOBALS['wpdb']->queries);
    }

    private static function row(int $id = 80): \stdClass
    {
        return (object) ['ID' => (string) $id, 'post_parent' => '10', 'post_type' => 'bcc_announcement'];
    }

    private function repo(): AnnouncementRepository
    {
        return new AnnouncementRepository('fixture_posts', 'fixture_meta', 'fixture_comments');
    }
}
