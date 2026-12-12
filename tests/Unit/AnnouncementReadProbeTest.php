<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Trust\Onchain\Services\PagePowerContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementReadProbeTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/announcement-read-probe-stubs.php';
        $GLOBALS['wpdb'] = new \AnnouncementReadProbeDb();
    }

    #[DataProvider('reads')]
    public function testUntrustedReadsRefuseBeforeProjection(string $method, array $arguments): void
    {
        $GLOBALS['wpdb']->readable = false;
        $GLOBALS['wpdb']->last_result = [(object) ['ID' => 80, 'post_title' => 'Earlier result']];
        $this->expectException(RepositoryException::class);
        $this->repository()->$method(...$arguments);
    }

    #[DataProvider('reads')]
    public function testConfirmedEmptyReadsRemainOrdinaryAbsence(string $method, array $arguments): void
    {
        $result = $this->repository()->$method(...$arguments);
        self::assertSame(str_starts_with($method, 'find') ? null : ['rows' => [], 'has_more' => false], $result);
        self::assertSame(1, $GLOBALS['wpdb']->queries);
    }

    #[DataProvider('reads')]
    public function testDriverNumericStringsAndNullableProjectionRemainIntact(string $method, array $arguments): void
    {
        $author = $arguments[1] instanceof PagePowerContext ? $arguments[1]->actorId
            : (is_array($arguments[1]) ? $arguments[1]['operator_user_id'] : 7);
        $row = self::row((string) $author);
        $GLOBALS['wpdb']->rows = [$row];
        $result = $this->repository()->$method(...$arguments);
        self::assertSame($row, str_starts_with($method, 'find') ? $result : $result['rows'][0]);
        self::assertSame('kept', $row->additional_projection);
        self::assertNull($row->comments_enabled);
    }

    #[DataProvider('malformedRows')]
    public function testMalformedRawProjectionIsUnavailable(mixed $row): void
    {
        $GLOBALS['wpdb']->rows = [$row];
        $this->expectException(RepositoryException::class);
        $this->repository()->findPublic(10, 80);
    }

    public static function malformedRows(): array
    {
        $missingBody = self::row();
        unset($missingBody->post_content);
        $missingNullable = self::row();
        unset($missingNullable->archived_at);
        $badText = self::row();
        $badText->post_title = ['unexpected'];
        $badNumeric = self::row();
        $badNumeric->ID = 'unexpected';
        $badNullable = self::row();
        $badNullable->comments_enabled = false;
        return [[$missingBody], [$missingNullable], [$badText], [$badNumeric], [$badNullable], [['unexpected']], [null]];
    }

    public function testMalformedDriverCollectionIsUnavailable(): void
    {
        $GLOBALS['wpdb']->rows = null;
        $this->expectException(RepositoryException::class);
        $this->repository()->listActive(10, 25, null);
    }

    #[DataProvider('mismatchedBindings')]
    public function testRawProducerMustMatchItsRequestedBinding(string $method, array $arguments, string $field, string $value): void
    {
        $row = self::row();
        $row->{$field} = $value;
        $GLOBALS['wpdb']->rows = [$row];
        $this->expectException(RepositoryException::class);
        $this->repository()->$method(...$arguments);
    }

    public static function mismatchedBindings(): array
    {
        $owner = ['decision' => 'operator', 'reason' => null, 'operator_user_id' => 7];
        $actor = new PagePowerContext(7, 10, 22, 'administrator', true, []);
        return [
            ['findPublic', [10, 80], 'post_parent', '11'],
            ['findPublic', [10, 80], 'ID', '81'],
            ['listActive', [10, 25, null], 'post_parent', '11'],
            ['findForOwner', [10, $owner, 80], 'post_author', '23'],
            ['findForActor', [10, $actor, 80], 'post_author', '23'],
            ['listForActor', [10, $actor, ['draft'], 25, null], 'post_author', '23'],
        ];
    }

    private static function row(string $author = '7'): \stdClass
    {
        return (object) ['ID' => '80', 'post_title' => 'Fixture', 'post_excerpt' => 'Summary',
            'post_content' => 'Saved body', 'post_status' => 'publish', 'post_author' => $author,
            'post_parent' => '10', 'post_date_gmt' => '2026-01-01 00:00:00',
            'post_modified_gmt' => '2026-01-01 00:00:00', 'is_pinned' => '0',
            'archived_at' => null, 'comments_enabled' => null, 'publish_at' => null,
            'additional_projection' => 'kept'];
    }

    public static function reads(): array
    {
        $owner = ['decision' => 'operator', 'reason' => null, 'operator_user_id' => 7];
        $actor = new PagePowerContext(22, 10, 7, 'administrator', true, []);
        return [
            ['findPublic', [10, 80]],
            ['findForOwner', [10, $owner, 80]],
            ['findForActor', [10, $actor, 80]],
            ['listForOwner', [10, $owner, ['draft'], 25, null]],
            ['listForActor', [10, $actor, ['draft'], 25, null]],
            ['listActive', [10, 25, null]],
            ['listArchived', [10, 25, null]],
        ];
    }

    private function repository(): AnnouncementRepository
    {
        return new AnnouncementRepository('fixture_posts', 'fixture_meta', 'fixture_comments');
    }
}
