<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\PublicExclusionRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A FAILED user_info read must never be cached as "no row".
 *
 * getByUserId() feeds Permissions::is_not_suspended() through
 * TrustReadService::isSuspended(). get_row() returns null on a database error
 * exactly as it does for a user with no row, and that null used to be cached
 * for BCC_TRUST_CACHE_USER (5 minutes). One blip therefore made a SUSPENDED
 * user read as not suspended for five minutes, on every gate.
 *
 * A failed read still returns null (the gates fail open on a read error, on
 * purpose), but it is not cached, so the next call retries and sees the real
 * row. Both failure signals are covered: query() returning false WITH
 * last_error, and returning false WITHOUT it (wpdb's not-ready path), where the
 * previous query's rows are still in last_result.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UserInfoReadFailureTest extends TestCase
{
    private const USER = 140;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/user-info-read-stubs.php';
        $GLOBALS['__bcc_cache'] = [];
        $GLOBALS['__bcc_logs']  = [];
    }

    private static function suspendedRow(): object
    {
        return (object) ['user_id' => (string) self::USER, 'is_suspended' => '1'];
    }

    public function testAFailedReadIsNotCachedSoTheNextCallSeesTheRealRow(): void
    {
        global $wpdb;
        $wpdb->script = [
            ['error' => 'Lost connection to MySQL server during query'],
            ['rows' => [self::suspendedRow()]],
        ];
        $repo = new UserInfoRepository();

        self::assertNull($repo->getByUserId(self::USER), 'a failed read answers null');
        self::assertSame([], $GLOBALS['__bcc_cache'], 'and is NOT cached');
        self::assertCount(1, $GLOBALS['__bcc_logs']);

        $row = $repo->getByUserId(self::USER);
        self::assertNotNull($row, 'the next call retries the database');
        self::assertSame('1', $row->is_suspended);
    }

    /**
     * query() can fail without setting last_error. get_row(null) would then
     * hand back the PREVIOUS query's row, here another user's, and the old
     * code would cache it under this user's key.
     */
    public function testASilentFailureDoesNotReturnOrCacheAStaleRow(): void
    {
        global $wpdb;
        $other = (object) ['user_id' => '999', 'is_suspended' => '0'];
        $wpdb->script = [['rows' => [$other]], ['silent' => true]];
        $repo = new UserInfoRepository();
        $repo->getByUserId(999);
        $GLOBALS['__bcc_cache'] = [];

        self::assertNull($repo->getByUserId(self::USER));
        self::assertSame([], $GLOBALS['__bcc_cache']);
    }

    /**
     * The suspension path needs "could not read" told apart from "no row":
     * getByUserIdOrThrow() throws on a failed read (and caches nothing),
     * while getByUserId() keeps answering null for its other callers.
     */
    public function testOrThrowThrowsOnAFailedReadAndCachesNothing(): void
    {
        global $wpdb;
        $wpdb->script = [['error' => 'Deadlock found when trying to get lock']];

        try {
            (new UserInfoRepository())->getByUserIdOrThrow(self::USER);
            self::fail('a failed read must throw, not answer "no row"');
        } catch (\BCC\Trust\Core\Exceptions\RepositoryException) {
            // expected
        }
        self::assertSame([], $GLOBALS['__bcc_cache']);
    }

    public function testOrThrowReturnsNullForAGenuinelyMissingRow(): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => []]];

        self::assertNull((new UserInfoRepository())->getByUserIdOrThrow(self::USER));
    }

    public function testAGenuinelyMissingRowIsStillCached(): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => []]];
        $repo = new UserInfoRepository();

        self::assertNull($repo->getByUserId(self::USER));
        self::assertSame(['bcc_trust:user_info_' . self::USER => ''], $GLOBALS['__bcc_cache']);

        self::assertNull($repo->getByUserId(self::USER));
        self::assertSame(1, $wpdb->queries, 'the cached "no row" is served without a second query');
    }

    public function testAFoundRowIsCachedAndReturned(): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => [self::suspendedRow()]]];

        $row = (new UserInfoRepository())->getByUserId(self::USER);

        self::assertSame('1', $row?->is_suspended);
        self::assertEquals(self::suspendedRow(), $GLOBALS['__bcc_cache']['bcc_trust:user_info_' . self::USER] ?? null);
    }

    // ── suspendedAmongOrUnknown (F-90: the feed's reactor faces) ─────────

    public function testSuspendedAmongReturnsTheSuspendedIds(): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => [(object) ['user_id' => '22']]]];

        self::assertSame([22], (new UserInfoRepository())->suspendedAmongOrUnknown([21, 22, 23]));
    }

    public function testSuspendedAmongIsNullNotEmptyWhenTheReadFails(): void
    {
        global $wpdb;
        $wpdb->script = [['error' => 'Lost connection to MySQL server during query']];

        self::assertNull((new UserInfoRepository())->suspendedAmongOrUnknown([21, 22, 23]));
    }

    public function testSuspendedAmongIsNullOnASilentFailureWithAStaleBuffer(): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => [(object) ['user_id' => '99']]], ['rows' => [(object) ['usr_id' => '99']]], ['silent' => true]];
        $repo = new UserInfoRepository();
        self::assertSame([99], $repo->suspendedAmongOrUnknown([99]));

        self::assertNull($repo->suspendedAmongOrUnknown([21]), 'a stale previous row must not be returned');
    }

    /** @return array<string, array{array<string, mixed>}> how the second read, the ban, can fail */
    public static function banReadFailures(): array
    {
        return ['error' => [['error' => 'Lost connection']], 'silent' => [['silent' => true]]];
    }

    /** @param array<string, mixed> $failure */
    #[\PHPUnit\Framework\Attributes\DataProvider('banReadFailures')]
    public function testSuspendedAmongIsNullWhenTheBanCannotBeRead(array $failure): void
    {
        global $wpdb;
        // The table is there, so the failure is not "no PeepSo".
        $wpdb->script = [['rows' => [(object) ['user_id' => '22']]], $failure, ['rows' => [(object) ['Tables' => 'wp_peepso_users']]]];

        self::assertNull((new UserInfoRepository())->suspendedAmongOrUnknown([21, 22]));
    }

    public function testSuspendedAmongAddsTheBannedOnce(): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => [(object) ['user_id' => '22']]], ['rows' => [(object) ['usr_id' => '22'], (object) ['usr_id' => '23']]]];

        self::assertSame([22, 23], (new UserInfoRepository())->suspendedAmongOrUnknown([21, 22, 23]));
    }

    public function testSuspendedAmongSkipsTheQueryForNoIds(): void
    {
        global $wpdb;

        self::assertSame([], (new UserInfoRepository())->suspendedAmongOrUnknown([0, -3]));
        self::assertSame(0, $wpdb->queries);
    }

    // ── allSuspendedOrUnknown (the trending hashtags' count) ─────────────

    /** @return list<object> the rows with these row ids; the member is the row id + 1000 */
    private static function suspendedRows(int $from, int $to): array
    {
        return array_map(static fn (int $id): object => (object) ['id' => (string) $id, 'user_id' => (string) ($id + 1000)], range($from, $to));
    }

    /** Read on, from the last ROW id, until a batch comes back short. */
    public function testEverySuspendedMemberIsReadWhateverTheirNumber(): void
    {
        global $wpdb;
        $n = UserInfoRepository::SUSPENDED_BATCH;
        $wpdb->script = [
            ['rows' => self::suspendedRows(1, $n)],
            ['rows' => self::suspendedRows($n + 1, 2 * $n)],
            ['rows' => self::suspendedRows(2 * $n + 7, 2 * $n + 7)],
        ];

        self::assertSame([...range(1001, 1000 + 2 * $n), 2 * $n + 1007], (new UserInfoRepository())->allSuspendedOrUnknown());
        self::assertCount(4, $wpdb->statements, 'three batches, then the bans');
        self::assertSame(
            array_map(static fn (int $after): string => "WHERE is_suspended = 1 AND id > {$after} ORDER BY id ASC LIMIT {$n}", [0, $n, 2 * $n]),
            array_map(static fn (string $sql): string => (string) preg_replace(['/\s+/', '/^.*(?=WHERE)/'], [' ', ''], $sql), array_slice($wpdb->statements, 0, 3))
        );
    }

    /** Banned in PeepSo counts as suspended, each member once, whatever the number of bans. */
    public function testEveryBannedMemberIsInTheList(): void
    {
        global $wpdb;
        $bans = static fn (int $from, int $to): array => ['rows' => array_map(static fn (int $id): object => (object) ['usr_id' => (string) $id], range($from, $to))];
        // The ban repository reads 200 rows at a time.
        $wpdb->script = [['rows' => self::suspendedRows(1, 1)], $bans(1001, 1200), $bans(1201, 1400), $bans(1407, 1407)];

        self::assertSame([...range(1001, 1400), 1407], (new UserInfoRepository())->allSuspendedOrUnknown());
        self::assertSame(
            [0, 1200, 1400],
            array_map(static fn (string $sql): int => preg_match('/usr_id > (\d+) AND/', $sql, $m) === 1 ? (int) $m[1] : -1, array_slice($wpdb->statements, 1))
        );
    }

    /** @param array<string, mixed> $failure */
    #[\PHPUnit\Framework\Attributes\DataProvider('banReadFailures')]
    public function testAllSuspendedIsUnknownWhenTheBansCannotBeRead(array $failure): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => self::suspendedRows(1, 1)], $failure, ['rows' => [(object) ['Tables' => 'wp_peepso_users']]]];

        self::assertNull((new UserInfoRepository())->allSuspendedOrUnknown());
    }

    /** Exactly one full batch: one more read, which is empty, and it ends. */
    public function testAFullLastBatchEndsTheRead(): void
    {
        global $wpdb;
        $n = UserInfoRepository::SUSPENDED_BATCH;
        $wpdb->script = [['rows' => self::suspendedRows(1, $n)], ['rows' => []]];

        self::assertCount($n, (new UserInfoRepository())->allSuspendedOrUnknown() ?? []);
        self::assertSame(3, $wpdb->queries, 'with the read of the bans');
    }

    public function testNobodySuspendedIsAnEmptyListNotUnknown(): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => []]];

        self::assertSame([], (new UserInfoRepository())->allSuspendedOrUnknown());
    }

    /** One batch that fails, with or without last_error, is no answer: never the part that was read. */
    #[\PHPUnit\Framework\Attributes\TestWith([['error' => 'Lost connection to MySQL server during query']])]
    #[\PHPUnit\Framework\Attributes\TestWith([['silent' => true]])]
    public function testOneFailedBatchIsUnknownNotAPartialList(array $failure): void
    {
        global $wpdb;
        $wpdb->script = [['rows' => self::suspendedRows(1, UserInfoRepository::SUSPENDED_BATCH)], $failure];

        self::assertNull((new UserInfoRepository())->allSuspendedOrUnknown());
        self::assertCount(1, $GLOBALS['__bcc_logs']);
    }

    /** Neither list is cached, so a second read in the same request sees what changed since. */
    public function testTheSuspendedAndTheStaffListAreReadEveryTime(): void
    {
        global $wpdb;
        $repo = new UserInfoRepository();
        $wpdb->script = [['rows' => self::suspendedRows(1, 1)], ['rows' => []], ['rows' => self::suspendedRows(1, 2)], ['rows' => [(object) ['usr_id' => '7']]]];
        self::assertSame([1001], $repo->allSuspendedOrUnknown());
        self::assertSame([1001, 1002, 7], $repo->allSuspendedOrUnknown());

        $wpdb->script = [['rows' => [(object) ['user_id' => '5']]], ['rows' => [(object) ['user_id' => '5'], (object) ['user_id' => '6']]]];
        self::assertSame([5], PublicExclusionRepository::excludedAuthorIds());
        self::assertSame([5, 6], PublicExclusionRepository::excludedAuthorIds());
    }
}
