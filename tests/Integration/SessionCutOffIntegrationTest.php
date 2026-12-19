<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Repositories\TokenStateRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * S2: the site-wide session cut-off and the breach switch's reads and
 * deletes, on a real engine.
 *
 * What only a real engine can show:
 *   - the token-state read carries the cut-off in the SAME statement
 *     (UNION ALL of usermeta and the one wp_options row) without an
 *     "Illegal mix of collations" when wp_options is in another collation
 *     than wp_usermeta, as on sites whose tables were created at different
 *     times;
 *   - the stored value is read as a number (CAST … AS SIGNED): empty or
 *     non-numeric text is "no cut-off", never an error;
 *   - the write only ever raises the value, comparing NUMBERS (a 9-digit
 *     value must not beat a 10-digit one as text would), creates the row
 *     with autoload off, and raises over a non-numeric value, under
 *     WordPress's own sql_mode and under a strict one;
 *   - the holder counts skip emptied lists; the push delete runs in
 *     batches until the table is empty.
 *
 * Every value is a throwaway; the suite deletes its own option row, usermeta
 * rows and push rows.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(TokenStateRepository::class)]
#[CoversClass(PushSubscriptionRepository::class)]
final class SessionCutOffIntegrationTest extends TestCase
{
    private const MEMBER_A = 977101;
    private const MEMBER_B = 977102;
    private const MEMBER_C = 977103;
    private const MEMBER_D = 977104;

    /** WordPress strips these from every connection (wpdb::set_sql_mode()). */
    private const WP_INCOMPATIBLE_SQL_MODES = ['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI'];

    private static string $originalSqlMode = '';
    private string $options = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $wpdb = $GLOBALS['wpdb'];
        self::$originalSqlMode = (string) $wpdb->get_var('SELECT @@SESSION.sql_mode');
    }

    public static function tearDownAfterClass(): void
    {
        $GLOBALS['wpdb']->query("SET SESSION sql_mode = '" . self::$originalSqlMode . "'");
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        \BCC\Core\Log\Logger::reset();
        $this->options = $wpdb->options;
        self::useSqlMode(self::wordPressSqlMode());
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->options = $this->options;
        $wpdb->query('DROP TABLE IF EXISTS wp_s2_options_other');
        self::useSqlMode(self::wordPressSqlMode());
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", TokenStateRepository::CUT_OFF_OPTION));
        $wpdb->query(
            'DELETE FROM ' . $wpdb->usermeta . ' WHERE user_id IN ('
            . implode(',', [self::MEMBER_A, self::MEMBER_B, self::MEMBER_C, self::MEMBER_D]) . ')'
        );
    }

    private static function wordPressSqlMode(): string
    {
        return implode(',', array_values(array_filter(
            explode(',', self::$originalSqlMode),
            static fn (string $mode): bool => $mode !== '' && !in_array(strtoupper($mode), self::WP_INCOMPATIBLE_SQL_MODES, true)
        )));
    }

    private static function useSqlMode(string $mode): void
    {
        $GLOBALS['wpdb']->query("SET SESSION sql_mode = '" . $mode . "'");
    }

    /** Store the option row as text, exactly as given. */
    private static function store(string $value, string $autoload = 'off'): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            TokenStateRepository::CUT_OFF_OPTION,
            $value,
            $autoload
        ));
        self::assertSame('', $wpdb->last_error);
    }

    private static function storedText(): ?string
    {
        $wpdb = $GLOBALS['wpdb'];
        $v = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", TokenStateRepository::CUT_OFF_OPTION));
        return $v === null ? null : (string) $v;
    }

    private static function meta(int $userId, string $key, string $value): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) VALUES (%d, %s, %s)",
            $userId,
            $key,
            $value
        ));
        self::assertSame('', $wpdb->last_error);
    }

    // ── Read ────────────────────────────────────────────────────────────────

    public function testNoRowIsNoCutOff(): void
    {
        self::assertSame(0, TokenStateRepository::readCutOff());
        self::assertSame(['tv' => 0, 'denylist' => [], 'retired' => [], 'cut_off' => 0], TokenStateRepository::read(self::MEMBER_A));
    }

    /** The cut-off arrives in the same statement as the member's own rows. */
    public function testTheTokenStateReadCarriesTheCutOff(): void
    {
        self::meta(self::MEMBER_A, TokenStateRepository::TOKEN_VERSION_KEY, '3');
        self::assertTrue(TokenStateRepository::raiseCutOff(1900000000));

        $wpdb = $GLOBALS['wpdb'];
        $wpdb->resetQueryCount();
        $state = TokenStateRepository::read(self::MEMBER_A);

        self::assertSame(1, $wpdb->queryCount, 'one statement');
        self::assertSame(3, $state['tv'] ?? null);
        self::assertSame(1900000000, $state['cut_off'] ?? null);
        self::assertSame(1900000000, TokenStateRepository::readCutOff());
    }

    /** @return array<string, array{string, int}> */
    public static function storedValues(): array
    {
        return [
            'a number'            => ['1900000000', 1900000000],
            'empty'               => ['', 0],
            'zero'                => ['0', 0],
            'not a number'        => ['zzz', 0],
            'negative'            => ['-5', 0],
            'a number, then text' => ['12abc', 0],
            'padded'              => [' 1900000000 ', 0],
            'a trailing newline'  => ["1900000000\n", 0],
            'nineteen digits'     => ['1234567890123456789', 0],
        ];
    }

    /**
     * A stored value counts only as 1 to 18 digits; anything else is "no
     * cut-off". Read without an error in WordPress's sql_mode and in a
     * strict one.
     */
    #[DataProvider('storedValues')]
    public function testAStoredValueIsReadAsANumber(string $stored, int $expected): void
    {
        self::store($stored);

        foreach ([self::wordPressSqlMode(), 'STRICT_TRANS_TABLES'] as $mode) {
            self::useSqlMode($mode);
            self::assertSame($expected, TokenStateRepository::readCutOff(), $mode);
            self::assertSame($expected, TokenStateRepository::read(self::MEMBER_A)['cut_off'] ?? null, $mode);
            self::assertSame('', $GLOBALS['wpdb']->last_error, $mode);
        }
    }

    // ── Write ───────────────────────────────────────────────────────────────

    public function testTheFirstRaiseCreatesTheRowWithAutoloadOff(): void
    {
        self::assertTrue(TokenStateRepository::raiseCutOff(1900000000));

        $wpdb = $GLOBALS['wpdb'];
        self::assertSame('off', $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", TokenStateRepository::CUT_OFF_OPTION)));
        self::assertSame('1900000000', self::storedText());
    }

    /**
     * A row that exists with another autoload (re-created by hand, as in
     * runbook §9d) is set back to off by every raise, also when the value
     * does not move.
     */
    public function testEveryRaiseSetsAutoloadBackToOff(): void
    {
        self::store('1900000000', 'on');

        self::assertTrue(TokenStateRepository::raiseCutOff(1800000000));

        $wpdb = $GLOBALS['wpdb'];
        self::assertSame('off', $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", TokenStateRepository::CUT_OFF_OPTION)));
        self::assertSame('1900000000', self::storedText());
    }

    /** @return array<string, array{string}> */
    public static function sqlModes(): array
    {
        return [
            "WordPress's own" => ['wordpress'],
            'strict'          => ['STRICT_TRANS_TABLES'],
        ];
    }

    #[DataProvider('sqlModes')]
    public function testTheCutOffNeverMovesBack(string $mode): void
    {
        if ($mode !== 'wordpress') {
            self::useSqlMode($mode);
        }

        self::assertTrue(TokenStateRepository::raiseCutOff(1900000000));
        self::assertTrue(TokenStateRepository::raiseCutOff(1800000000), 'an unchanged row is not a failure');
        self::assertSame(1900000000, TokenStateRepository::readCutOff());

        self::assertTrue(TokenStateRepository::raiseCutOff(1900000001));
        self::assertSame(1900000001, TokenStateRepository::readCutOff());
    }

    /** GREATEST compares numbers: as text, '999999999' would beat '1000000000'. */
    public function testTheRaiseComparesNumbersNotText(): void
    {
        self::store('999999999');

        self::assertTrue(TokenStateRepository::raiseCutOff(1000000000));
        self::assertSame(1000000000, TokenStateRepository::readCutOff());
        self::assertSame('1000000000', self::storedText());
    }

    /** @return array<string, array{string, string}> */
    public static function valuesThatAreNoCutOff(): array
    {
        $out = [];
        foreach (['zzz', '12abc', '-5', '', ' 1950000000 ', "1950000000\n", '1234567890123456789'] as $stored) {
            foreach (self::sqlModes() as $label => [$mode]) {
                $out[var_export($stored, true) . ', ' . $label] = [$stored, $mode];
            }
        }
        return $out;
    }

    /**
     * A stored value that is no cut-off never blocks the switch, whatever the
     * sql_mode: it is replaced. (Under a strict mode, a CAST that truncates
     * inside the write would be an error.)
     */
    #[DataProvider('valuesThatAreNoCutOff')]
    public function testTheRaiseReplacesAValueThatIsNoCutOff(string $stored, string $mode): void
    {
        self::store($stored);
        if ($mode !== 'wordpress') {
            self::useSqlMode($mode);
        }

        self::assertTrue(TokenStateRepository::raiseCutOff(1900000000), (string) $GLOBALS['wpdb']->last_error);
        self::assertSame(1900000000, TokenStateRepository::readCutOff());
        self::assertSame('1900000000', self::storedText());
    }

    // ── Collations ──────────────────────────────────────────────────────────

    /**
     * The second value: whether naming the column (the control) is refused.
     * Two Unicode collations cannot be mixed; latin1 against utf8mb4 is
     * converted (the Unicode side wins), so it has no control.
     *
     * @return array<string, array{string, bool}>
     */
    public static function otherCollations(): array
    {
        return [
            'utf8mb4_general_ci' => ['CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci', true],
            'latin1'             => ['CHARACTER SET latin1 COLLATE latin1_swedish_ci', false],
        ];
    }

    /**
     * wp_options in another collation than wp_usermeta: the one-statement
     * read still works. The control shows the hazard is real: the same UNION
     * naming the option_name COLUMN instead of the literal key is refused.
     */
    #[DataProvider('otherCollations')]
    public function testTheReadWorksWhenTheOptionsTableHasAnotherCollation(string $charset, bool $columnIsRefused): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query(
            "CREATE TABLE wp_s2_options_other (
                option_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                option_name VARCHAR(191) NOT NULL DEFAULT '',
                option_value LONGTEXT NOT NULL,
                autoload VARCHAR(20) NOT NULL DEFAULT 'yes',
                PRIMARY KEY (option_id),
                UNIQUE KEY option_name (option_name)
            ) {$charset}"
        );
        self::assertSame('', $wpdb->last_error);
        $wpdb->options = 'wp_s2_options_other';

        self::meta(self::MEMBER_A, TokenStateRepository::TOKEN_VERSION_KEY, '2');
        self::assertTrue(TokenStateRepository::raiseCutOff(1900000000));

        $state = TokenStateRepository::read(self::MEMBER_A);
        self::assertSame(2, $state['tv'] ?? null, (string) $wpdb->last_error);
        self::assertSame(1900000000, $state['cut_off'] ?? null);
        self::assertSame('off', $wpdb->get_var("SELECT autoload FROM wp_s2_options_other WHERE option_name = 'bcc_session_cut_off'"));

        if ($columnIsRefused) {
            $wpdb->query(
                "(SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = " . self::MEMBER_A . ")
                 UNION ALL
                 (SELECT option_name, option_value FROM wp_s2_options_other WHERE option_name = 'bcc_session_cut_off')"
            );
            self::assertStringContainsString('Illegal mix of collations', $wpdb->last_error, 'the control: naming the column is refused');
        }
    }

    // ── Who holds a sign-in ─────────────────────────────────────────────────

    public function testHoldersAreCountedAndListedWithoutEmptiedLists(): void
    {
        $key = TokenStateRepository::WP_SESSIONS_KEY;
        self::meta(self::MEMBER_A, $key, serialize(['h' => ['expiration' => 2000000000]]));
        self::meta(self::MEMBER_B, $key, 'a:0:{}');
        self::meta(self::MEMBER_C, $key, '');
        self::meta(self::MEMBER_D, $key, serialize(['i' => ['expiration' => 2000000000]]));
        self::meta(self::MEMBER_D, $key, serialize(['j' => ['expiration' => 2000000000]]));

        // Only this suite's members: the count is over every member, so compare with a base.
        $wpdb = $GLOBALS['wpdb'];
        $others = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value NOT IN ('', 'a:0:{}') AND user_id NOT IN (%d, %d, %d, %d)",
            $key,
            self::MEMBER_A,
            self::MEMBER_B,
            self::MEMBER_C,
            self::MEMBER_D
        ));

        self::assertSame($others + 2, TokenStateRepository::countMembersHolding($key));
        self::assertSame([self::MEMBER_A], TokenStateRepository::membersHolding($key, self::MEMBER_A - 1, 1));
        self::assertSame([self::MEMBER_D], TokenStateRepository::membersHolding($key, self::MEMBER_A, 10));
        self::assertSame([], TokenStateRepository::membersHolding($key, self::MEMBER_D, 10));
    }

    // ── Push subscriptions ──────────────────────────────────────────────────

    /** Every row goes, a batch at a time; the count reads it back. */
    public function testEveryPushSubscriptionIsDeletedInBatches(): void
    {
        require_once dirname(__DIR__, 2) . '/includes/database/schema-push-subscriptions.php';
        bcc_trust_create_push_subscriptions_table();
        $wpdb  = $GLOBALS['wpdb'];
        $table = $wpdb->prefix . 'bcc_push_subscriptions';
        $repo  = new PushSubscriptionRepository();

        // Throwaway rows: 2 300, so three statements (1 000, 1 000, 300).
        $values = [];
        for ($i = 1; $i <= 2300; $i++) {
            $values[] = sprintf("(%d, 'https://push.example.test/%d', '%s', 'p', 'a')", 977100 + ($i % 4), $i, hash('sha256', (string) $i));
        }
        $existing = $repo->countAll();
        self::assertIsInt($existing);
        foreach (array_chunk($values, 500) as $chunk) {
            $wpdb->query("INSERT INTO {$table} (user_id, endpoint, endpoint_hash, p256dh_key, auth_key) VALUES " . implode(',', $chunk));
            self::assertSame('', $wpdb->last_error);
        }
        self::assertSame($existing + 2300, $repo->countAll());

        $wpdb->resetQueryCount();
        self::assertSame($existing + 2300, $repo->deleteAll());
        self::assertSame(intdiv($existing + 2300, 1000) + 1, $wpdb->queryCount, 'full batches, then a short one');
        self::assertSame(0, $repo->countAll());
    }
}
