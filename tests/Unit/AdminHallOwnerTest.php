<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Services\AdminHallsService;
use BCC\Trust\Onchain\Repositories\HallRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * E-59: the owner in the admin view of a Hall. "none" only after a read that
 * ran; a failed one is "unknown", and the rest of the Hall stays usable.
 */
#[CoversClass(AdminHallsService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminHallOwnerTest extends TestCase
{
    private const HALL  = 601;
    private const OWNER = 7;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/hall-provision-stubs.php';
        \HallTestState::reset();
        HallRepository::reset();
        $GLOBALS['__hall_owner_rows'] = [self::OWNER => ['user_id' => '7', 'user_login' => 'login', 'display_name' => 'Pat Doe', 'handle' => 'pat']];
        eval('namespace BCC\Trust\Onchain\Repositories; final class AdminValidatorRepository { public static function users(array $ids): array {
            if ($GLOBALS["__hall_owner_rows"] === null) { throw new RepositoryReadFailure(self::class, "users", "test"); }
            return array_intersect_key($GLOBALS["__hall_owner_rows"], array_flip($ids)); } }');
        eval('function get_avatar_url($id) { return "https://example.test/" . $id . ".png"; }');

        HallRepository::$isHall[self::HALL]         = true;
        PeepSoGroupRepository::$groups[self::HALL] = (object) ['id' => '601', 'post_name' => 'defi', 'post_title' => 'DeFi', 'post_content' => '', 'member_count' => '4'];
        PeepSoGroupRepository::$owners              = [self::HALL => self::OWNER];
    }

    /** @return array<string, mixed> */
    private static function hall(): array
    {
        return (new AdminHallsService())->get(self::HALL)['hall'];
    }

    public function testTheOwnerIsShownAsStaffSeeMembers(): void
    {
        self::assertSame([
            'state' => 'ok',
            'user'  => ['user_id' => 7, 'handle' => 'pat', 'display_name' => 'Pat Doe', 'avatar_url' => 'https://example.test/7.png'],
        ], self::hall()['owner']);
    }

    public function testAHallWithoutAnOwnerSaysSo(): void
    {
        PeepSoGroupRepository::$owners = [];
        self::assertSame(['state' => 'none', 'user' => null], self::hall()['owner']);
    }

    /** ⭐ A Hall whose name could not be read is not "no such Hall". */
    public function testNamesThatCannotBeReadAreUnavailable(): void
    {
        PeepSoGroupRepository::$groupsFail = true;
        self::assertSame(
            ['error' => 'bcc_unavailable', 'message' => "This Hall couldn't be read just now."],
            (new AdminHallsService())->get(self::HALL)
        );

        PeepSoGroupRepository::$groupsFail = false;
        PeepSoGroupRepository::$groups     = [];
        self::assertSame('bcc_not_found', (new AdminHallsService())->get(self::HALL)['error'], 'read, and gone');
    }

    /** ⭐ */
    public function testAFailedReadIsUnknownAndNeverNone(): void
    {
        PeepSoGroupRepository::$owners = null;
        self::assertSame(['state' => 'unknown', 'user' => null], self::hall()['owner']);
        self::assertSame('DeFi', self::hall()['name']);

        PeepSoGroupRepository::$owners = [self::HALL => self::OWNER];
        $GLOBALS['__hall_owner_rows']  = null;
        self::assertSame(['state' => 'unknown', 'user' => null], self::hall()['owner'], 'the name could not be read');

        $GLOBALS['__hall_owner_rows'] = [];
        self::assertSame(['state' => 'unknown', 'user' => null], self::hall()['owner'], 'the account went between the two reads');
    }
}
