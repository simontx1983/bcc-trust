<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\NotificationRepository;
use BCC\Trust\Tests\Support\UserMetaWpdb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-649: the email-digest opt-in read can say "I could not read", not only
 * yes or no.
 *
 * NotificationRepository::hasUserMetaFlag() is the read behind the cron's
 * per-member consent re-check and the unsubscribe endpoint's write
 * confirmation. It used to be get_col() plus a `last_error` check, which
 * sees a driver error but not a bail that returns before wpdb::flush():
 * there `last_error` is empty and `last_result` still holds the PREVIOUS
 * query's rows, so the read answered from another query's data. It now
 * goes through bcc-core's probed user-meta read and answers null for both.
 *
 * These cases run bcc-core's REAL UserMetaRepository over
 * tests/Support/UserMetaWpdb, which models both failure modes and refuses
 * any other statement — so the delegation is proven, not assumed. The
 * run-level consequences (Failed, not Skipped; the window kept) are in
 * EmailDigestAdminControlsTest.
 */
#[CoversClass(NotificationRepository::class)]
#[Group('unit')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EmailDigestOptInReadFailureTest extends TestCase
{
    private const KEY = 'bcc_notif_pref_email_digest';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Support/UserMetaWpdb.php';
        UserMetaWpdb::loadCore();
        $GLOBALS['wpdb'] = new UserMetaWpdb();
    }

    private static function db(): UserMetaWpdb
    {
        return $GLOBALS['wpdb'];
    }

    private static function optedIn(int $userId): ?bool
    {
        return (new NotificationRepository())->hasUserMetaFlag($userId, self::KEY, true);
    }

    /**
     * The stale-result false positive: a previous query's row saying '1'
     * is still in last_result when this read bails before flush(). The
     * old read answered "opted in" from it; the member had opted out.
     */
    public function testABailBeforeFlushDoesNotAnswerFromThePreviousQuerysRows(): void
    {
        self::db()->meta[1][self::KEY] = ['0'];
        self::db()->last_result        = [(object) ['user_id' => '1', 'meta_key' => self::KEY, 'meta_value' => '1']];
        self::db()->bailBeforeFlush    = true;
        self::assertNotSame([], self::db()->last_result, 'anti-vacuity: the stale rows are really there');

        self::assertNull(self::optedIn(1));
        self::assertSame(1, self::db()->reads, 'the read was attempted, not skipped');
    }

    /** A silent failure is not "not opted in". */
    public function testABailBeforeFlushIsUnknownNotFalse(): void
    {
        self::db()->meta[1][self::KEY] = ['1'];
        self::db()->bailBeforeFlush    = true;

        self::assertNull(self::optedIn(1));
    }

    /** The half the old `last_error` check did catch must keep working. */
    public function testADriverErrorIsUnknown(): void
    {
        self::db()->meta[1][self::KEY] = ['1'];
        self::db()->failRead           = true;

        self::assertNull(self::optedIn(1));
    }

    /**
     * Known-positive control, no fault armed. Without it, a read that
     * always answered null would pass the three cases above.
     *
     * Identical duplicate rows confirm (DISTINCT did the same); different
     * values do not, whichever comes first — the "1 first" row is what
     * separates every-row from first-row semantics.
     */
    public function testAHealthyReadAnswersFromEveryStoredRow(): void
    {
        $repo  = new NotificationRepository();
        $cases = [
            'opted in'                 => [['1'], true],
            'opted out'                => [['0'], false],
            'never saved'              => [[], false],
            'conflicting, 0 first'     => [['0', '1'], false],
            'conflicting, 1 first'     => [['1', '0'], false],
            'identical duplicate rows' => [['1', '1'], true],
        ];
        foreach ($cases as $name => [$rows, $expected]) {
            self::db()->meta[1][self::KEY] = $rows;
            self::assertSame($expected, $repo->hasUserMetaFlag(1, self::KEY, true), $name);
        }

        self::db()->meta[1][self::KEY] = ['0', '0'];
        self::assertTrue($repo->hasUserMetaFlag(1, self::KEY, false), 'a saved opt-out, duplicated, is confirmed');
        self::db()->meta[1][self::KEY] = ['0', '1'];
        self::assertFalse($repo->hasUserMetaFlag(1, self::KEY, false), 'conflicting rows confirm neither direction');
    }

    /**
     * An error left by an earlier, unrelated statement is not this read's
     * failure. The old read never cleared it, so one earlier error would
     * have suppressed every digest for the rest of a run.
     */
    public function testAStaleErrorFromAnEarlierStatementDoesNotPoisonThisRead(): void
    {
        self::db()->meta[1][self::KEY] = ['1'];
        self::db()->last_error         = 'an earlier query failed';

        self::assertTrue(self::optedIn(1));
    }

    /**
     * `$fresh = true` is load-bearing: a consent decision is never served
     * from the per-request memo, which cannot see a write made by another
     * process while a cron run is under way.
     */
    public function testAnOptOutWrittenBetweenTwoReadsIsSeenByTheSecond(): void
    {
        self::db()->meta[1][self::KEY] = ['1'];
        self::assertTrue(self::optedIn(1));

        self::db()->meta[1][self::KEY] = ['0'];   // another process wrote
        self::assertFalse(self::optedIn(1));
        self::assertSame(2, self::db()->reads, 'both answers came from the table');
    }
}
