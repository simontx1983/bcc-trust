<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Support\MemberDirectoryTypeCounts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The set behind GET /members?type=… and its chip: the owners of a page of
 * the type who show the pages they run. The route itself is driven over real
 * rows in TypeFilterIntegrationTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MemberDirectoryTypeCounts::class)]
final class TypeFilterFollowsTheSwitchTest extends TestCase
{
    private const SWITCH_KEY = 'bcc_show_operator_on_profile';

    protected function setUp(): void
    {
        eval('namespace BCC\Core\Repositories; final class PeepSoPageRepository {
            /** @var array<string, list<int>> */ public static array $owners = [];
            /** @return list<int> */
            public static function getUserIdsOwningPagesOfType(string $type): array { return self::$owners[$type] ?? []; }
        }');
        if (!function_exists('get_user_meta')) {
            eval('function get_user_meta(int $id, string $key = "", bool $single = false) { return ""; }');
        }
        UserMetaRepository::$rows           = [];
        UserMetaRepository::$unreadable     = [];
        UserMetaRepository::$unreadableKeys = [];
        UserMetaRepository::$memo           = [];
        UserMetaRepository::$reads          = [];
        UserMetaRepository::$memoize        = true; // as the real class does
    }

    /** @param list<int> $owners @return list<int>|null */
    private static function listed(array $owners): ?array
    {
        \BCC\Core\Repositories\PeepSoPageRepository::$owners = ['validator' => $owners, 'project' => [99]];

        return MemberDirectoryTypeCounts::ownersOrUnknown('validator');
    }

    public function testOnlyOwnersWhoShowTheirPagesAreListed(): void
    {
        UserMetaRepository::$rows = [
            12 => [self::SWITCH_KEY => ['0']],
            13 => [self::SWITCH_KEY => ['1']],
            14 => ['bcc_show_verifications_on_profile' => ['0']],
        ];

        self::assertSame([11, 13, 14], self::listed([11, 12, 13, 14]), 'never set (11, 14) means shown');
        self::assertCount(1, UserMetaRepository::$reads, 'one read for the set');
    }

    public function testASwitchThatCannotBeReadIsUnknownNotShown(): void
    {
        UserMetaRepository::$unreadable = [12 => true];

        self::assertNull(self::listed([11, 12, 13]));
    }

    public function testATypeNobodyOwnsReadsNoSwitch(): void
    {
        self::assertSame([], self::listed([]));
        self::assertSame([], UserMetaRepository::$reads);
    }

    /** More owners than one read may ask for: read in parts, not refused. */
    public function testALongListIsReadInParts(): void
    {
        $last   = UserMetaRepository::BATCH_MAX + 2;
        $owners = range(1, $last);
        UserMetaRepository::$rows = [5 => [self::SWITCH_KEY => ['0']], $last => [self::SWITCH_KEY => ['0']]];

        self::assertSame(array_values(array_diff($owners, [5, $last])), self::listed($owners));
        self::assertCount(2, UserMetaRepository::$reads);
    }
}
