<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\DigestSendLedgerRepository;
use BCC\Trust\Core\Repositories\OptionClaimRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-618 against a REAL MySQL — the half the unit suite cannot prove.
 *
 * ⚠⚠ WHY THIS FILE HAS TO EXIST. The unit suite's `$wpdb` double
 * implements the ledger's PK-collision behaviour and the cooldown's
 * `WHERE … CAST(option_value AS UNSIGNED) <= %d` condition ITSELF, in
 * PHP. That was measured, not assumed: stripping the condition out of
 * the real SQL leaves the entire unit suite green. So every unit
 * assertion about "the second caller loses" is really an assertion about
 * the double, and the atomicity it is standing in for is exactly the
 * property that stops a member being emailed twice.
 *
 * What is pinned here, and nowhere else:
 *   - the ledger's PRIMARY KEY actually refuses the second claim, so the
 *     INSERT IGNORE returns 0 rather than writing a duplicate row;
 *   - the cooldown's conditional UPDATE is decided by MySQL, including
 *     the affected-rows semantics the claim reads as its answer;
 *   - a garbage stored stamp self-heals rather than wedging the job, ON
 *     BOTH ENGINES. This is the case that earned the file: a bare
 *     CAST over garbage warns on MariaDB but ERRORS on MySQL under
 *     STRICT_TRANS_TABLES, so the claim refused forever there while the
 *     production engine passed. MariaDB alone would not have caught it;
 *   - the columns and key the schema file declares are the ones the
 *     repository's statements rely on.
 *
 * ⚠⚠ THE mariadb GROUP IS NOT OPTIONAL FOR THIS FILE. Production runs
 * MariaDB 11.8, and the MariaDB job runs `--group mariadb` only, so a file
 * without the attribute is simply never executed against the engine that
 * actually serves members — while the job still reports PASS. Measured, not
 * assumed: without it the MariaDB job executed 1582 tests both with and
 * without this file, so its green said nothing about this code. Every
 * assertion here is about SQL the two engines do not treat alike, which is
 * the whole reason that group exists (`FOR SHARE` parsed on MySQL and was a
 * syntax error on MariaDB for months — see the job's comment in ci.yml).
 */
#[Group('integration')]
#[Group('mariadb')]
final class DigestDuplicateSendIntegrationTest extends TestCase
{
    private const WINDOW = '2026-11-30 15:00:00';
    private const KEY    = 'itest_digest_claim';

    private static string $ledger = '';

    public static function setUpBeforeClass(): void
    {
        self::$ledger = TableRegistry::digestSends();
    }

    protected function tearDown(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('DELETE FROM `' . self::$ledger . '` WHERE user_id BETWEEN 900000 AND 999999');
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", self::KEY));
    }

    // ── the ledger's primary key ────────────────────────────────────────

    public function testTheSecondClaimForTheSameWindowIsRefusedByThePrimaryKey(): void
    {
        self::assertTrue(
            DigestSendLedgerRepository::claimOrUnknown(900001, self::WINDOW),
            'the first caller wins'
        );
        self::assertFalse(
            DigestSendLedgerRepository::claimOrUnknown(900001, self::WINDOW),
            'MySQL refuses the duplicate, so INSERT IGNORE affects 0 rows'
        );

        $wpdb = $GLOBALS['wpdb'];
        $rows = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM `' . self::$ledger . '` WHERE user_id = %d AND window_start = %s',
            900001,
            self::WINDOW
        ));
        self::assertSame(1, $rows, 'exactly one row — a second would mean a second email');
    }

    public function testADifferentWindowAndADifferentMemberAreBothSeparateClaims(): void
    {
        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(900002, self::WINDOW));

        self::assertTrue(
            DigestSendLedgerRepository::claimOrUnknown(900002, '2026-12-07 15:00:00'),
            'next week is a fresh claim, not a permanent block'
        );
        self::assertTrue(
            DigestSendLedgerRepository::claimOrUnknown(900003, self::WINDOW),
            'and the key is per member, not global'
        );
    }

    public function testAReleasedClaimCanBeRetriedAndThenBlocksAgain(): void
    {
        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(900004, self::WINDOW));
        self::assertTrue(DigestSendLedgerRepository::release(900004, self::WINDOW));

        self::assertTrue(
            DigestSendLedgerRepository::claimOrUnknown(900004, self::WINDOW),
            'a failed send must be retryable'
        );
        self::assertFalse(
            DigestSendLedgerRepository::claimOrUnknown(900004, self::WINDOW),
            'and the retry re-arms the guard'
        );
    }

    public function testTheLedgerColumnsAndKeyAreWhatTheStatementsRelyOn(): void
    {
        $wpdb = $GLOBALS['wpdb'];

        $columns = $wpdb->get_results($wpdb->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
              ORDER BY ORDINAL_POSITION',
            self::$ledger
        ));
        $names = array_map(static fn ($c) => $c->COLUMN_NAME, $columns);
        self::assertSame(['user_id', 'window_start', 'sent_at'], $names);

        $pk = $wpdb->get_results($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = 'PRIMARY'
              ORDER BY SEQ_IN_INDEX",
            self::$ledger
        ));
        self::assertSame(
            ['user_id', 'window_start'],
            array_map(static fn ($c) => $c->COLUMN_NAME, $pk),
            'the composite PK IS the duplicate-send guard'
        );
    }

    public function testTheSweepDeletesPastWindowsAndKeepsTheLiveOne(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $old  = gmdate('Y-m-d H:i:s', time() - (60 * DAY_IN_SECONDS));
        $live = gmdate('Y-m-d H:i:s', time() - (2 * DAY_IN_SECONDS));

        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(900005, $old));
        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(900006, $live));

        DigestSendLedgerRepository::sweep();

        self::assertSame(
            '0',
            (string) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM `' . self::$ledger . '` WHERE user_id = %d',
                900005
            )),
            'the stale window aged out'
        );
        self::assertSame(
            '1',
            (string) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM `' . self::$ledger . '` WHERE user_id = %d',
                900006
            )),
            'the live claim survived, or the guard it provides would be gone'
        );
    }

    // ── the cooldown, decided by MySQL ──────────────────────────────────

    public function testOnlyOneOfTwoClaimsInTheSameInstantWins(): void
    {
        $now = 1764662400;

        self::assertTrue(OptionClaimRepository::tryClaim(self::KEY, 300, $now));
        self::assertFalse(
            OptionClaimRepository::tryClaim(self::KEY, 300, $now),
            'the row exists and the stamp is inside the window, so MySQL matches nothing'
        );
    }

    public function testTheWindowBoundaryIsDecidedByMysqlNotByPhp(): void
    {
        $now = 1764662400;
        self::assertTrue(OptionClaimRepository::tryClaim(self::KEY, 300, $now));

        self::assertFalse(
            OptionClaimRepository::tryClaim(self::KEY, 300, $now + 299),
            'one second short'
        );
        self::assertTrue(
            OptionClaimRepository::tryClaim(self::KEY, 300, $now + 300),
            'exactly at the boundary the conditional UPDATE matches'
        );
        self::assertSame($now + 300, OptionClaimRepository::lastClaimAt(self::KEY));
    }

    public function testANonNumericStampSelfHealsOnBothEnginesInsteadOfWedging(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::KEY,
            'not-a-timestamp'
        ));

        self::assertTrue(
            OptionClaimRepository::tryClaim(self::KEY, 300, 1764662400),
            'the numeric guard counts garbage as 0, older than any window, so the job cannot wedge'
        );
        self::assertSame(
            1764662400,
            OptionClaimRepository::lastClaimAt(self::KEY),
            'and the garbage is REPLACED — otherwise the next claim meets it again'
        );
    }

    public function testAnOverlongDigitStringSelfHealsRatherThanOverflowing(): void
    {
        // All digits, so a REGEXP that only asked "is it numeric" would let
        // this through to the CAST and hit the SAME promotion: it overflows
        // BIGINT UNSIGNED. The digit bound is what keeps it out.
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::KEY,
            str_repeat('9', 25)
        ));

        self::assertTrue(
            OptionClaimRepository::tryClaim(self::KEY, 300, 1764662400),
            'an unusable stamp must not be able to hold the window shut'
        );
        self::assertSame(1764662400, OptionClaimRepository::lastClaimAt(self::KEY));
    }

    public function testAFutureStampHoldsTheWindowUntilItPasses(): void
    {
        $now = 1764662400;
        self::assertTrue(OptionClaimRepository::tryClaim(self::KEY, 300, $now + 10000));

        self::assertFalse(
            OptionClaimRepository::tryClaim(self::KEY, 300, $now),
            'a stamp in the future blocks claims — the safe direction, and the existing behaviour'
        );
    }

    public function testErasureDeletesOnlyThatMembersLedgerRows(): void
    {
        // The wiring lives in UserLifecycleService's purge map; what is
        // proved HERE is the half a source-text pin cannot prove, that the
        // (table, column) pair the map names actually matches this schema.
        // A wrong column name would make the purge a silent no-op.
        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(900007, self::WINDOW));
        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(900008, self::WINDOW));

        \BCC\Trust\Core\Repositories\PageReadModelRepository::deleteUserData(900007, [
            TableRegistry::digestSends() => 'user_id',
        ]);

        $wpdb = $GLOBALS['wpdb'];
        self::assertSame(
            '0',
            (string) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM `' . self::$ledger . '` WHERE user_id = %d',
                900007
            )),
            'the erased member keeps no row'
        );
        self::assertSame(
            '1',
            (string) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM `' . self::$ledger . '` WHERE user_id = %d',
                900008
            )),
            'and nobody else loses theirs'
        );
    }

    public function testMailedSinceReportsOnlyTheMembersMailedInsideTheFloor(): void
    {
        // F-618 item 5, against the real engine: the unit suite's double
        // answers this WHERE clause in PHP, so the IN list, the datetime
        // comparison and DISTINCT are only ever decided by MySQL here.
        $recent = gmdate('Y-m-d H:i:s', time() - (2 * DAY_IN_SECONDS));
        $stale  = gmdate('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS));

        $wpdb = $GLOBALS['wpdb'];
        $insert = 'INSERT INTO `' . self::$ledger . '` (user_id, window_start, sent_at) VALUES (%d, %s, %s)';
        $wpdb->query($wpdb->prepare($insert, 900010, self::WINDOW, $recent));
        $wpdb->query($wpdb->prepare($insert, 900011, '2026-10-05 15:00:00', $stale));

        $floor  = gmdate('Y-m-d H:i:s', time() - (6 * DAY_IN_SECONDS));
        $mailed = DigestSendLedgerRepository::mailedSince([900010, 900011, 900012], $floor);

        self::assertIsArray($mailed);
        self::assertArrayHasKey(900010, $mailed, 'mailed 2 days ago, inside the 6-day floor');
        self::assertArrayNotHasKey(900011, $mailed, 'mailed 30 days ago, so this week is due');
        self::assertArrayNotHasKey(900012, $mailed, 'never mailed at all');
    }

    public function testMailedSinceIgnoresMembersOutsideTheRequestedSet(): void
    {
        // The IN list must bound the answer: a run pages 500 members at a
        // time and must not be told about anyone outside its page.
        self::assertTrue(DigestSendLedgerRepository::claimOrUnknown(900013, self::WINDOW));

        $floor  = gmdate('Y-m-d H:i:s', time() - (6 * DAY_IN_SECONDS));
        $mailed = DigestSendLedgerRepository::mailedSince([900014], $floor);

        self::assertSame([], $mailed, 'only the ids asked about may come back');
    }

    public function testTheClaimRowIsNotAutoloaded(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        OptionClaimRepository::tryClaim(self::KEY, 300, 1764662400);

        self::assertSame(
            'no',
            (string) $wpdb->get_var($wpdb->prepare(
                "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
                self::KEY
            )),
            'a per-run claim must never join the autoloaded option payload'
        );
    }
}
