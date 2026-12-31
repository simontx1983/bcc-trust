<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Mentions\MentionPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Who may be mentioned follows each member's current settings. The double of
 * PeepSo's user search (filter-visible-stubs.php) keeps results as
 * WP_User_Query does; FilterVisibleTest holds the control for that.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MentionPolicy::class)]
final class MentionPolicyFollowsVisibilityTest extends TestCase
{
    private const AUTHOR = 7;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/filter-visible-stubs.php';
        $GLOBALS['__bcc_fv'] = ['visible' => [11 => true, 12 => true], 'admin' => false, 'constructed' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_fv']);
    }

    /** @return iterable<string, array{list<int>}> */
    public static function mentions(): iterable
    {
        yield 'one person'     => [[11]];
        yield 'several people' => [[12, 11]];
    }

    /** @param list<int> $ids */
    #[DataProvider('mentions')]
    public function testAMemberWhoChangesTheirVisibilityCountsSoAtTheNextMention(array $ids): void
    {
        self::assertSame($ids, MentionPolicy::filterMentionable(self::AUTHOR, $ids));

        unset($GLOBALS['__bcc_fv']['visible'][11]);
        self::assertSame(array_values(array_diff($ids, [11])), MentionPolicy::filterMentionable(self::AUTHOR, $ids));

        $GLOBALS['__bcc_fv']['visible'][11] = true;
        self::assertSame($ids, MentionPolicy::filterMentionable(self::AUTHOR, $ids));
    }

    public function testNoTotalIsCountedAndNoNamesAreReadForTheOrder(): void
    {
        MentionPolicy::filterMentionable(self::AUTHOR, [11]);

        self::assertCount(1, $GLOBALS['__bcc_fv']['constructed']);
        $args = $GLOBALS['__bcc_fv']['constructed'][0]['args'];
        self::assertFalse($args['count_total'] ?? null);
        self::assertSame(['username', 'ASC'], [$args['orderby'] ?? null, $args['order'] ?? null]);
    }
}
