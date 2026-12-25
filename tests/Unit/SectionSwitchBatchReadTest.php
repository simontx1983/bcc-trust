<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Tests\Support\UserMetaWpdb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What a section switch costs for a list of members, counted with bcc-core's
 * REAL reader over a `$wpdb` double: one statement per CHUNK_USERS members,
 * up to the 5,000 the verified filter can ask for. The reader's memo is
 * bounded, which the autoloaded double does not model.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ProfileSectionVisibility::class)]
#[CoversClass(ProfileAccess::class)]
final class SectionSwitchBatchReadTest extends TestCase
{
    private const SWITCH_KEY = 'bcc_show_verifications_on_profile';

    private UserMetaWpdb $db;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Support/CoreSibling.php';
        require_once dirname(__DIR__) . '/Support/UserMetaWpdb.php';
        UserMetaWpdb::loadCore();
        $this->db        = new UserMetaWpdb();
        $GLOBALS['wpdb'] = $this->db;
    }

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'one'                      => [1];
        yield 'one batch'                => [1000];
        yield 'the most the filter asks' => [5000];
        yield 'more than the memo holds' => [5001];
    }

    #[DataProvider('sizes')]
    public function testALongListCostsOneStatementPerPart(int $members): void
    {
        $this->db->meta = [$members => [self::SWITCH_KEY => ['0']]]; // the last member switched it off

        $off = ProfileSectionVisibility::switchedOffAmongOrUnknown(ProfileSectionVisibility::SECTION_VERIFICATIONS, range(1, $members));

        self::assertSame([$members], $off);
        self::assertSame((int) ceil($members / UserMetaRepository::CHUNK_USERS), $this->db->reads);
    }

    /** The list and the single question read one stored value the same way. */
    public function testTheListAnswersAsTheSingleQuestionDoes(): void
    {
        $stored = [1 => ['1'], 2 => ['0'], 3 => [''], 4 => ['1', '0'], 5 => ['unexpected'], 6 => ['true']];
        foreach ($stored as $id => $values) {
            $this->db->meta[$id] = [self::SWITCH_KEY => $values];
        }
        $expected = [1 => true, 2 => false, 3 => true, 4 => false, 5 => false, 6 => true, 7 => true]; // 7: never set

        self::assertSame($expected, ProfileAccess::showFlagsOrUnknown(range(1, 7), self::SWITCH_KEY));
        foreach ($expected as $id => $shown) {
            self::assertSame($shown, ProfileAccess::showFlagOrUnknown($id, self::SWITCH_KEY), "member {$id}");
        }
    }

    public function testAFailedReadIsUnknownForTheListAndTheSingleQuestion(): void
    {
        $this->db->failRead = true;

        self::assertNull(ProfileAccess::showFlagsOrUnknown([1, 2], self::SWITCH_KEY));
        self::assertNull(ProfileAccess::showFlagOrUnknown(1, self::SWITCH_KEY));
        self::assertNull(ProfileSectionVisibility::switchedOffAmongOrUnknown(ProfileSectionVisibility::SECTION_VERIFICATIONS, [1, 2]));
    }
}
