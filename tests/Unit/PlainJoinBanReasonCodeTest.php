<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\MyGroupsEndpoint;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * F-662 (private tracker): the plain group join (POST /me/groups/:id/join)
 * refuses a banned caller with the same `error.data.reason_code` the
 * delegator join sends for a moderator removal, `opt_out_active`, so a
 * client can tell it from the other 403s on this route (closed, invite-only,
 * reputation) without reading the message.
 *
 * Through the REAL MyGroupsEndpoint::postJoin, with the doubles of
 * my-groups-oracle-stubs.php. Separate processes: the stubs declare final
 * classes at their FQNs.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PlainJoinBanReasonCodeTest extends TestCase
{
    private const USER = 140;
    private const OPEN = 4210;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/my-groups-oracle-stubs.php';

        $GLOBALS['__bcc_susp_fixture'] = ['user_id' => self::USER, 'suspended' => false, 'throttled' => false];
        $GLOBALS['__bcc_mg'] = [
            'contexts'    => [
                self::OPEN => new GroupContext(self::OPEN, GroupType::User, PeepSoPrivacy::Open, false, null, null, null),
            ],
            'memberships' => [],
            'writes'      => [],
        ];

        $class  = new ReflectionClass(GroupsService::class);
        $groups = $class->newInstanceWithoutConstructor();
        $class->getProperty('groupContextResolver')->setValue($groups, new GroupContextResolver());
        (new ReflectionClass(Plugin::class))->getProperty('groupsService')->setValue(Plugin::instance(), $groups);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function join(): array
    {
        $response = (new MyGroupsEndpoint())->postJoin(new \WP_REST_Request(['id' => self::OPEN]));
        $data     = $response->get_data();

        return [$response->get_status(), is_array($data) ? $data : []];
    }

    public function testABannedCallerIsRefusedWithOptOutActiveAndNothingIsWritten(): void
    {
        $GLOBALS['__bcc_mg']['memberships'][self::USER][self::OPEN] = 'banned';

        [$status, $data] = self::join();

        self::assertSame(403, $status);
        self::assertSame('bcc_permission_denied', $data['error']['code'] ?? null);
        self::assertSame(
            'A moderator removed you from this community, so you cannot rejoin it.',
            $data['error']['message'] ?? null
        );
        self::assertSame(['reason_code' => 'opt_out_active'], $data['error']['data'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_mg']['writes']);
    }

    public function testControlAnOpenGroupWithNoBanReachesTheWriter(): void
    {
        [$status] = self::join();

        self::assertNotSame(403, $status);
        self::assertNotSame([], $GLOBALS['__bcc_mg']['writes'], 'the open join must reach the writer, so the ban test above is not vacuous');
    }
}
