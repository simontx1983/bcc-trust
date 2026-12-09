<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Repositories\TrustGateMinRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-477: the ONE reader of `_bcc_trust_gate_min`, shared by the join door,
 * the group page and both list surfaces, over bcc-core's PostMetaRepository
 * double (tests/Stubs/core-post-meta-double.php, autoloaded).
 *
 *   - no row (or only empty rows) is 0: no minimum, a real answer;
 *   - duplicate rows: the HIGHEST counts;
 *   - a non-empty value that is not a number is unknown (null) for THAT group;
 *   - a read that cannot be trusted is unknown for EVERY group asked;
 *   - a list is read in BATCH_MAX chunks, never refused as too large.
 *
 * Separate processes: the double's static answers must not leak.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TrustGateMinRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        PostMetaRepository::reset();
    }

    /** @param list<string> $rows */
    private static function rows(int $groupId, array $rows): void
    {
        PostMetaRepository::$answers[$groupId] = $rows === [] ? [] : [TrustGateMinRepository::META_KEY => $rows];
    }

    /** @return iterable<string, array{0: list<string>, 1: int|null}> */
    public static function folds(): iterable
    {
        yield 'no row is no minimum'              => [[], 0];
        yield 'an empty row is no minimum'        => [[''], 0];
        yield 'one value'                         => [['50'], 50];
        yield 'the HIGHEST duplicate counts'      => [['25', '75'], 75];
        yield 'the highest, in either order'      => [['75', '25'], 75];
        yield 'whitespace is trimmed'             => [[' 50 '], 50];
        yield 'a non-numeric value is unknown'    => [['abc'], null];
        yield 'a non-numeric beside a number too' => [['25', 'fifty'], null];
    }

    /** @param list<string> $rows */
    #[DataProvider('folds')]
    public function testOneGroupsRowsFoldToItsMinimum(array $rows, ?int $expected): void
    {
        self::rows(4301, $rows);

        self::assertSame($expected, TrustGateMinRepository::forGroup(4301));
        self::assertSame([4301 => $expected], TrustGateMinRepository::forGroups([4301]));
    }

    public function testAReadThatCannotBeTrustedIsUnknownForEveryGroup(): void
    {
        self::rows(1, ['50']);
        PostMetaRepository::$failAll = true;

        self::assertNull(TrustGateMinRepository::forGroups([1, 2]));
        self::assertNull(TrustGateMinRepository::forGroup(1));
    }

    public function testAnUnusableValueOnOneGroupLeavesTheOthersAnswered(): void
    {
        self::rows(1, ['abc']);
        self::rows(2, ['25']);

        self::assertSame([1 => null, 2 => 25, 3 => 0], TrustGateMinRepository::forGroups([1, 2, 3]));
    }

    public function testTheListIsReadInOneCallPerBatchMaxChunkAndNeverRefused(): void
    {
        $ids = range(1, PostMetaRepository::BATCH_MAX + 1);

        $out = TrustGateMinRepository::forGroups($ids);

        self::assertNotNull($out, 'a list above BATCH_MAX is chunked, not refused as unknown');
        self::assertCount(PostMetaRepository::BATCH_MAX + 1, $out);
        self::assertCount(2, PostMetaRepository::$calls, 'two chunks');
        self::assertSame([TrustGateMinRepository::META_KEY], PostMetaRepository::$calls[0]['keys']);
        self::assertCount(PostMetaRepository::BATCH_MAX, PostMetaRepository::$calls[0]['ids']);
        self::assertCount(1, PostMetaRepository::$calls[1]['ids']);
    }

    public function testNoIdsIsNoReadAndNoAnswer(): void
    {
        self::assertSame([], TrustGateMinRepository::forGroups([0, -1]));
        self::assertSame(0, TrustGateMinRepository::forGroup(0));
        self::assertSame([], PostMetaRepository::$calls);
    }
}
