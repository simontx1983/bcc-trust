<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\UsersEndpoint;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The set behind GET /members?verified=…: a member who switched their
 * Verifications section off is not in it, for any viewer, and a switch that
 * can't be read lists nobody. The route itself, its total included, is driven
 * over real rows in VerifiedFilterIntegrationTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(UsersEndpoint::class)]
#[CoversClass(ProfileSectionVisibility::class)]
final class VerifiedFilterFollowsTheSwitchTest extends TestCase
{
    private const SWITCH_KEY = 'bcc_show_verifications_on_profile';

    protected function setUp(): void
    {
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

    /** @param list<int> $ids @return list<int> */
    private static function listed(array $ids): array
    {
        /** @var list<int> */
        return (new ReflectionMethod(UsersEndpoint::class, 'withVerificationsShown'))->invoke(null, $ids);
    }

    public function testOnlyMembersWhoShowTheSectionAreListed(): void
    {
        UserMetaRepository::$rows = [12 => [self::SWITCH_KEY => ['0']], 13 => [self::SWITCH_KEY => ['1']]];

        self::assertSame([11, 13], self::listed([11, 12, 13]), 'never set (11) means shown');
        self::assertCount(1, UserMetaRepository::$reads, 'one read for the set');
    }

    public function testASwitchThatCannotBeReadListsNobody(): void
    {
        UserMetaRepository::$unreadable = [12 => true];

        self::assertSame([], self::listed([11, 12, 13]));
    }

    /** More members than one read may ask for: read in parts, not refused. */
    public function testALongListIsReadInParts(): void
    {
        $ids  = range(1, UserMetaRepository::BATCH_MAX + 2);
        $last = UserMetaRepository::BATCH_MAX + 2;
        UserMetaRepository::$rows = [5 => [self::SWITCH_KEY => ['0']], $last => [self::SWITCH_KEY => ['0']]];

        self::assertSame(array_values(array_diff($ids, [5, $last])), self::listed($ids));
        self::assertSame(
            [UserMetaRepository::BATCH_MAX, 2],
            array_map(static fn (array $read): int => count($read['users']), UserMetaRepository::$reads)
        );
    }

    public function testAFailureInTheLastPartListsNobody(): void
    {
        UserMetaRepository::$unreadable = [UserMetaRepository::BATCH_MAX + 1 => true];

        self::assertSame([], self::listed(range(1, UserMetaRepository::BATCH_MAX + 1)));
    }
}
