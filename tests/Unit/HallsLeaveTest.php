<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\HallsEndpoint;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\HallsService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * DELETE /me/halls/:id/membership through the REAL HallsEndpoint::leave,
 * HallsService::leaveHall and GroupLeaveGuard (F-667, F-668, private
 * tracker).
 *
 *   - A Hall's owner gets 403 `hall_owner`, and the writer is never called.
 *     The writer refuses an owner anyway; that refusal used to surface as a
 *     non-retryable 503 "service unavailable".
 *   - A caller with no membership row gets the idempotent 200 without the
 *     writer being called. A stale primary pointer is still cleared.
 *   - The leave has its own 10 / 60 s bucket, as on the other three leave
 *     doors, checked before any read.
 *   - Unchanged: a failed read or a failed write is 503, a ban goes to the
 *     writer (which keeps it), and the pointer clears only after the write.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HallsLeaveTest extends TestCase
{
    private const USER = 140;
    private const HALL = 4300;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/halls-leave-stubs.php';

        $GLOBALS['__bcc_susp_fixture'] = [
            'user_id'   => self::USER,
            'suspended' => false,
            'throttled' => false,
            'user_meta' => [],
        ];
        $GLOBALS['__bcc_lg'] = [
            'halls'        => [self::HALL],
            'status'       => 'member',
            'reads'        => 0,
            'leaves'       => [],
            'audits'       => [],
            'meta_deletes' => [],
        ];

        (new ReflectionClass(Plugin::class))
            ->getProperty('hallsService')
            ->setValue(Plugin::instance(), new HallsService(new GroupContextResolver()));
    }

    private static function primaryIs(int $groupId): void
    {
        $GLOBALS['__bcc_susp_fixture']['user_meta'][self::USER]['bcc_primary_hall_group_id'] = (string) $groupId;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function leave(int $groupId = self::HALL): array
    {
        $response = (new HallsEndpoint())->leave(new \WP_REST_Request(['id' => $groupId]));
        $data     = $response->get_data();
        return [$response->get_status(), is_array($data) ? $data : []];
    }

    public function testTheOwnerIsToldSoWithHallOwnerAndNothingIsWritten(): void
    {
        $GLOBALS['__bcc_lg']['status'] = 'member_owner';
        self::primaryIs(self::HALL);

        [$status, $data] = self::leave();

        self::assertSame(403, $status);
        self::assertSame('bcc_forbidden', $data['error']['code'] ?? null);
        self::assertSame("A Hall's owner cannot leave it.", $data['error']['message'] ?? null);
        self::assertSame(['reason_code' => 'hall_owner'], $data['error']['data'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_lg']['leaves'], 'the writer must not be called for an owner');
        self::assertSame([], $GLOBALS['__bcc_lg']['meta_deletes'], 'an owner keeps their primary pointer');
    }

    public function testNoMembershipRowIsTheIdempotent200WithoutTheWriter(): void
    {
        $GLOBALS['__bcc_lg']['status'] = null;

        [$status, $data] = self::leave();

        self::assertSame(200, $status);
        self::assertTrue($data['data']['ok'] ?? null);
        self::assertSame(self::HALL, $data['data']['group_id'] ?? null);
        self::assertFalse($data['data']['primary_cleared'] ?? null);
        self::assertSame(
            ['is_member' => false, 'is_primary' => false, 'joined_at' => null],
            $data['data']['viewer_membership'] ?? null
        );
        self::assertSame([], $GLOBALS['__bcc_lg']['leaves'], 'no row: PeepSo member_leave must not run');
    }

    public function testNoMembershipRowStillClearsAStalePrimaryPointer(): void
    {
        $GLOBALS['__bcc_lg']['status'] = null;
        self::primaryIs(self::HALL);

        [$status, $data] = self::leave();

        self::assertSame(200, $status);
        self::assertTrue($data['data']['primary_cleared'] ?? null);
        self::assertSame([[self::USER, 'bcc_primary_hall_group_id']], $GLOBALS['__bcc_lg']['meta_deletes']);
        self::assertSame([], $GLOBALS['__bcc_lg']['leaves']);
    }

    public function testAMemberLeavesThroughTheWriterAndThePointerClearsAfterIt(): void
    {
        self::primaryIs(self::HALL);

        [$status, $data] = self::leave();

        self::assertSame(200, $status);
        self::assertTrue($data['data']['primary_cleared'] ?? null);
        self::assertSame([[self::USER, self::HALL]], $GLOBALS['__bcc_lg']['leaves']);
        self::assertSame([[self::USER, 'bcc_primary_hall_group_id']], $GLOBALS['__bcc_lg']['meta_deletes']);
    }

    public function testABannedCallerStillGoesToTheWriterWhichKeepsTheBan(): void
    {
        $GLOBALS['__bcc_lg']['status'] = 'banned';

        [$status] = self::leave();

        self::assertSame(200, $status);
        self::assertSame([[self::USER, self::HALL]], $GLOBALS['__bcc_lg']['leaves']);
    }

    public function testAMembersFailedWriteIs503AndKeepsThePointer(): void
    {
        $GLOBALS['__bcc_lg']['leave_result'] = false;
        self::primaryIs(self::HALL);

        [$status, $data] = self::leave();

        self::assertSame(503, $status);
        self::assertSame('bcc_unavailable', $data['error']['code'] ?? null);
        self::assertArrayNotHasKey('data', $data['error'] ?? []);
        self::assertSame([], $GLOBALS['__bcc_lg']['meta_deletes']);
    }

    public function testAFailedMembershipReadIs503AndNothingIsWritten(): void
    {
        $GLOBALS['__bcc_lg']['read_failed'] = true;

        [$status, $data] = self::leave();

        self::assertSame(503, $status);
        self::assertSame('bcc_unavailable', $data['error']['code'] ?? null);
        self::assertSame([], $GLOBALS['__bcc_lg']['leaves']);
    }

    /** Not "no such Hall": the same answer for every id, and nothing is read or written after it. */
    public function testAHallLookupThatDidNotRunIs503ForEveryId(): void
    {
        $GLOBALS['__bcc_lg']['lookup_failed'] = true;

        $there = self::leave();

        self::assertSame(503, $there[0]);
        self::assertSame('bcc_unavailable', $there[1]['error']['code'] ?? null);
        self::assertSame($there, self::leave(9999));
        self::assertSame([self::USER, self::USER], $GLOBALS['__bcc_lg']['asked_for'], 'looked up for the caller');
        self::assertSame(0, $GLOBALS['__bcc_lg']['reads']);
        self::assertSame([], $GLOBALS['__bcc_lg']['leaves']);
    }

    public function testTheLeaveHasItsOwnBucketCheckedBeforeAnyRead(): void
    {
        [$status] = self::leave();
        self::assertSame(200, $status);
        self::assertSame(
            [['hall_leave:' . self::USER, 10, 60, null]],
            $GLOBALS['__bcc_susp_fixture']['throttle_calls'] ?? null
        );

        $GLOBALS['__bcc_susp_fixture']['throttled'] = true;
        $GLOBALS['__bcc_lg']['reads']  = 0;
        $GLOBALS['__bcc_lg']['leaves'] = [];

        [$status, $data] = self::leave();

        self::assertSame(429, $status);
        self::assertSame('bcc_rate_limited', $data['error']['code'] ?? null);
        self::assertSame(0, $GLOBALS['__bcc_lg']['reads'], 'throttle before any membership read');
        self::assertSame([], $GLOBALS['__bcc_lg']['leaves']);
    }

    public function testANonHallIs404BeforeTheMembershipIsRead(): void
    {
        $GLOBALS['__bcc_lg']['status'] = 'member_owner';

        [$status, $data] = self::leave(9999);

        self::assertSame(404, $status);
        self::assertSame('bcc_not_found', $data['error']['code'] ?? null);
        self::assertSame(0, $GLOBALS['__bcc_lg']['reads'], 'an owner of a non-Hall group learns nothing here');
        self::assertSame([], $GLOBALS['__bcc_lg']['leaves']);
    }
}
