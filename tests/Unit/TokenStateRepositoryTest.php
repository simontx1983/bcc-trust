<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\TokenStateRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-462: the REAL TokenStateRepository, through bcc-core's ProbesReads,
 * over the $wpdb double in tests/Stubs/token-state-wpdb-stubs.php.
 *
 * A failed read must be null (unknown), never "tv 0, empty lists".
 *
 * S2: the same query also brings the site-wide session cut-off (one
 * wp_options row, UNION ALL), and the repository writes it (only upwards)
 * and counts / lists the holders of WordPress's sign-in state for
 * `wp bcc-trust sessions revoke-all`. The real SQL (the digits-only cast in
 * both sql_modes, GREATEST, mixed collations) is pinned by
 * SessionCutOffIntegrationTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TokenStateRepositoryTest extends TestCase
{
    private const USER = 7;

    private \TokenStateWpdb $db;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/token-state-wpdb-stubs.php';
        $this->db = new \TokenStateWpdb();
        $GLOBALS['wpdb'] = $this->db;
    }

    public function testItReadsTheThreeValuesInOneQuery(): void
    {
        $this->db->put(self::USER, 'bcc_token_version', 5);
        $this->db->put(self::USER, 'bcc_jwt_denylist', ['abc' => 1900000000]);
        $this->db->put(self::USER, 'bcc_jwt_retired', ['def' => ['from' => 1, 'until' => 2]]);
        $this->db->put(self::USER, 'bcc_handle', 'alice');

        self::assertSame(
            ['tv' => 5, 'denylist' => [['abc' => 1900000000]], 'retired' => [['def' => ['from' => 1, 'until' => 2]]], 'cut_off' => 0],
            TokenStateRepository::read(self::USER)
        );
        self::assertCount(1, $this->db->queries);
    }

    /** S2: the cut-off comes back in the SAME query: no extra read per token. */
    public function testTheCutOffIsReadInTheSameQuery(): void
    {
        $this->db->put(self::USER, 'bcc_token_version', 5);
        $this->db->putOption('bcc_session_cut_off', '1900000000');

        $state = TokenStateRepository::read(self::USER);

        self::assertSame(1900000000, $state['cut_off'] ?? null);
        self::assertSame(5, $state['tv'] ?? null);
        self::assertCount(1, $this->db->queries);
    }

    public function testTheQueryIsBoundedAndNamesItsColumns(): void
    {
        TokenStateRepository::read(self::USER);

        $sql = (string) preg_replace('/\s+/', ' ', $this->db->queries[0]);
        self::assertStringContainsString('(SELECT meta_key, meta_value FROM wp_usermeta', $sql);
        self::assertStringNotContainsString('SELECT *', $sql);
        self::assertStringContainsString('WHERE user_id = 7', $sql);
        self::assertStringContainsString("meta_key IN ('bcc_token_version', 'bcc_jwt_denylist', 'bcc_jwt_retired')", $sql);
        self::assertStringContainsString('ORDER BY umeta_id ASC', $sql);
        // The meta half keeps its own bound; the option half is one row by
        // its unique name.
        self::assertMatchesRegularExpression('/ORDER BY umeta_id ASC LIMIT \d+ ?\) UNION ALL \(/', $sql);
        // S2: a literal key and a NUMBER, never two text columns (a UNION of
        // text columns in different collations fails outright).
        self::assertStringContainsString("(SELECT 'bcc_session_cut_off', IF(CHAR_LENGTH(option_value) BETWEEN 1 AND 18 AND option_value NOT REGEXP '[^0-9]', CAST(option_value AS SIGNED), 0) FROM wp_options WHERE option_name = 'bcc_session_cut_off')", $sql);
        self::assertStringNotContainsString('SELECT option_name', $sql);
    }

    public function testAnotherUsersRowsAreNotRead(): void
    {
        $this->db->put(8, 'bcc_token_version', 9);

        self::assertSame(0, TokenStateRepository::read(self::USER)['tv'] ?? null);
    }

    /** A real "no rows" is the right answer for a user never revoked. */
    public function testNoRowsIsTvZeroAndEmptyLists(): void
    {
        self::assertSame(['tv' => 0, 'denylist' => [], 'retired' => [], 'cut_off' => 0], TokenStateRepository::read(self::USER));
    }

    /**
     * S2: a stored value counts only as 1 to 18 digits; anything else reads
     * as "no cut-off" (0), which decode ignores. Only a database write can
     * store one; the next revoke-all repairs it.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function storedCutOffs(): array
    {
        return [
            'a time'            => ['1900000000', 1900000000],
            'empty'             => ['', 0],
            'zero'              => ['0', 0],
            'not a number'      => ['abc', 0],
            'negative'          => ['-5', 0],
            'a leading number'  => ['12abc', 0],
            'padded'            => [' 1900000000 ', 0],
            'a trailing newline' => ["1900000000\n", 0],
            'nineteen digits'   => ['1234567890123456789', 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storedCutOffs')]
    public function testAStoredCutOffReadsAsItsWholeNumberOrNone(string $stored, int $expected): void
    {
        $this->db->putOption('bcc_session_cut_off', $stored);

        self::assertSame($expected, TokenStateRepository::read(self::USER)['cut_off'] ?? null);
        self::assertSame($expected, TokenStateRepository::readCutOff());
    }

    /** The option row is not a meta row: it does not count toward the cap. */
    public function testTheCutOffRowDoesNotCountTowardTheCap(): void
    {
        for ($i = 0; $i < 29; $i++) {
            $this->db->put(self::USER, 'bcc_jwt_denylist', ['h' . $i => 1900000000]);
        }
        $this->db->putOption('bcc_session_cut_off', '1900000000');

        $state = TokenStateRepository::read(self::USER);

        self::assertCount(29, $state['denylist'] ?? []);
        self::assertSame(1900000000, $state['cut_off'] ?? null);
    }

    public function testReadCutOffIsZeroWithoutARowAndNullOnAFailedRead(): void
    {
        self::assertSame(0, TokenStateRepository::readCutOff());
        $sql = (string) preg_replace('/\s+/', ' ', $this->db->queries[0]);
        self::assertSame("SELECT IF(CHAR_LENGTH(option_value) BETWEEN 1 AND 18 AND option_value NOT REGEXP '[^0-9]', CAST(option_value AS SIGNED), 0) AS cut_off FROM wp_options WHERE option_name = 'bcc_session_cut_off' LIMIT 1", trim($sql));

        $this->db->putOption('bcc_session_cut_off', '1900000000');
        $this->db->mode = 'error';
        self::assertNull(TokenStateRepository::readCutOff());
        $this->db->mode = 'false_early';
        $this->db->last_result = [(object) ['cut_off' => '5']];
        self::assertNull(TokenStateRepository::readCutOff());
    }

    /**
     * S2: one statement, created with autoload off (never in alloptions or
     * the object cache), raised with a NUMERIC GREATEST.
     */
    public function testRaiseCutOffCreatesTheRowWithAutoloadOff(): void
    {
        self::assertTrue(TokenStateRepository::raiseCutOff(1900000000));

        self::assertSame('1900000000', $this->db->optionValues['bcc_session_cut_off'] ?? null);
        self::assertSame('off', $this->db->optionAutoload['bcc_session_cut_off'] ?? null);
        $sql = trim((string) preg_replace('/\s+/', ' ', $this->db->queries[0]));
        self::assertSame(
            "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('bcc_session_cut_off', 1900000000, 'off') "
            . "ON DUPLICATE KEY UPDATE option_value = GREATEST(IF(CHAR_LENGTH(option_value) BETWEEN 1 AND 18 AND option_value NOT REGEXP '[^0-9]', CAST(option_value AS SIGNED), 0), 1900000000), autoload = 'off'",
            $sql
        );
    }

    /**
     * S2: a row that exists with another autoload (re-created by hand, as in
     * runbook §9d) is set back to off by the next raise, even when the value
     * does not move.
     */
    public function testARaiseSetsAutoloadBackToOff(): void
    {
        $this->db->putOption('bcc_session_cut_off', '1900000000', 'on');

        self::assertTrue(TokenStateRepository::raiseCutOff(1800000000));

        self::assertSame('1900000000', $this->db->optionValues['bcc_session_cut_off'] ?? null);
        self::assertSame('off', $this->db->optionAutoload['bcc_session_cut_off'] ?? null);
    }

    public function testRaiseCutOffNeverLowersIt(): void
    {
        $this->db->putOption('bcc_session_cut_off', '1900000000');

        self::assertTrue(TokenStateRepository::raiseCutOff(1800000000));
        self::assertSame(1900000000, TokenStateRepository::readCutOff());

        self::assertTrue(TokenStateRepository::raiseCutOff(1900000100));
        self::assertSame(1900000100, TokenStateRepository::readCutOff());
    }

    /** A stored value that is not a number compares as 0, never as text. */
    public function testAStoredValueThatIsNotANumberCannotWin(): void
    {
        $this->db->putOption('bcc_session_cut_off', 'zzz');

        self::assertTrue(TokenStateRepository::raiseCutOff(1900000000));
        self::assertSame(1900000000, TokenStateRepository::readCutOff());
    }

    /** As numbers: as text, '999999999' would beat '1000000000'. */
    public function testTheRaiseComparesNumbers(): void
    {
        $this->db->putOption('bcc_session_cut_off', '999999999');

        self::assertTrue(TokenStateRepository::raiseCutOff(1000000000));
        self::assertSame('1000000000', $this->db->optionValues['bcc_session_cut_off'] ?? null);
    }

    public function testAFailedCutOffWriteIsFalse(): void
    {
        $this->db->mode = 'error';
        self::assertFalse(TokenStateRepository::raiseCutOff(1900000000));

        $this->db->mode = 'false_early';
        self::assertFalse(TokenStateRepository::raiseCutOff(1900000000));
    }

    /**
     * S2: nothing in the plugin reads the cut-off through get_option() (the
     * options cache could answer "none" after a failed read, and the row is
     * kept out of it): only this repository names the option.
     */
    public function testOnlyThisRepositoryNamesTheCutOffOption(): void
    {
        $root = dirname(__DIR__, 2);
        // app/ and includes/ (the admin tabs, migrations and config live
        // there), plus the two top-level files.
        $paths = [];
        foreach (['app', 'includes'] as $dir) {
            self::assertDirectoryExists($root . '/' . $dir);
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $paths[] = $file->getPathname();
                }
            }
        }
        foreach (['bcc-trust.php', 'uninstall.php'] as $top) {
            if (is_file($root . '/' . $top)) {
                $paths[] = $root . '/' . $top;
            }
        }
        self::assertGreaterThan(100, count($paths), 'the scan reached the plugin');

        $naming  = [];
        $calling = [];
        foreach ($paths as $path) {
            $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
            if (str_contains((string) file_get_contents($path), 'bcc_session_cut_off')) {
                $naming[] = $relative;
            }
            // An options-API call on the option, by its name or its constant.
            if (preg_match('/\b(get|update|add|delete)_option\s*\([^)]*(CUT_OFF_OPTION|bcc_session_cut_off)/', self::code($path)) === 1) {
                $calling[] = $relative;
            }
        }
        self::assertSame(['app/Domain/Core/Repositories/TokenStateRepository.php'], $naming);
        self::assertSame([], $calling);

        // No options-API call at all in the repository's code (comments aside).
        self::assertDoesNotMatchRegularExpression('/\b(get|update|add|delete)_option\s*\(/', self::code($root . '/app/Domain/Core/Repositories/TokenStateRepository.php'));
    }

    /** A PHP file's code with its comments removed. */
    private static function code(string $path): string
    {
        $out = '';
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }
        return $out;
    }

    /** S2: the sign-in-holder reads count and list only non-empty values. */
    public function testItCountsAndListsTheHoldersOfASignInKey(): void
    {
        $this->db->put(3, 'session_tokens', ['h' => ['expiration' => 1]]);
        $this->db->put(5, 'session_tokens', ['h' => ['expiration' => 1]]);
        $this->db->put(4, '_application_passwords', []);
        $this->db->put(6, '_application_passwords', [['uuid' => 'x']]);
        $this->db->put(9, '_application_passwords', [['uuid' => 'y']]);

        self::assertSame(2, TokenStateRepository::countMembersHolding(TokenStateRepository::WP_SESSIONS_KEY));
        self::assertSame(2, TokenStateRepository::countMembersHolding(TokenStateRepository::APP_PASSWORDS_KEY));
        self::assertSame([6, 9], TokenStateRepository::membersHolding(TokenStateRepository::APP_PASSWORDS_KEY, 0, 500));
        self::assertSame([9], TokenStateRepository::membersHolding(TokenStateRepository::APP_PASSWORDS_KEY, 6, 500));
        self::assertSame([6], TokenStateRepository::membersHolding(TokenStateRepository::APP_PASSWORDS_KEY, 0, 1));

        $sql = (string) preg_replace('/\s+/', ' ', $this->db->queries[3]);
        self::assertStringContainsString("WHERE meta_key = '_application_passwords' AND meta_value NOT IN ('', 'a:0:{}') AND user_id > 6 ORDER BY user_id ASC LIMIT 500", $sql);
    }

    public function testAFailedHolderReadIsNullNeverZero(): void
    {
        $this->db->put(3, 'session_tokens', ['h' => ['expiration' => 1]]);
        $this->db->mode = 'error';

        self::assertNull(TokenStateRepository::countMembersHolding(TokenStateRepository::WP_SESSIONS_KEY));
        self::assertNull(TokenStateRepository::membersHolding(TokenStateRepository::WP_SESSIONS_KEY, 0, 500));
    }

    public function testOnlyWordPressSignInKeysCanBeCounted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TokenStateRepository::countMembersHolding('bcc_token_version');
    }

    /**
     * F-495: update_metadata() INSERTS a second row when its look-up of the
     * existing one fails. The revocation is in that newer row, so the first
     * row (get_user_meta(…, true)'s answer) must not win: the highest does,
     * whichever row it is in.
     */
    public function testADuplicatedVersionReadsAsTheHighest(): void
    {
        $this->db->put(self::USER, 'bcc_token_version', 3);
        $this->db->put(self::USER, 'bcc_token_version', 9);
        $this->db->put(self::USER, 'bcc_token_version', 4);

        self::assertSame(9, TokenStateRepository::read(self::USER)['tv'] ?? null);
    }

    /** F-495: every stored list comes back, oldest row first; JwtToken takes the union. */
    public function testEveryRowOfADuplicatedListComesBack(): void
    {
        $this->db->put(self::USER, 'bcc_jwt_denylist', ['old' => 1900000000]);
        $this->db->put(self::USER, 'bcc_jwt_retired', ['r1' => ['from' => 1, 'until' => 2]]);
        $this->db->put(self::USER, 'bcc_jwt_denylist', ['new' => 1900000001]);

        $state = TokenStateRepository::read(self::USER);

        self::assertSame([['old' => 1900000000], ['new' => 1900000001]], $state['denylist'] ?? null);
        self::assertSame([['r1' => ['from' => 1, 'until' => 2]]], $state['retired'] ?? null);
    }

    /**
     * F-495: a FULL read may have left rows out (the tv row among them, if
     * older list rows stacked up), so it is unknown, not a partial answer.
     */
    public function testAFullReadIsNull(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->db->put(self::USER, 'bcc_jwt_denylist', ['h' . $i => 1900000000]);
        }
        $this->db->put(self::USER, 'bcc_token_version', 6);

        self::assertNull(TokenStateRepository::read(self::USER));
    }

    /** One row under the cap is still a whole answer. */
    public function testOneRowUnderTheCapIsRead(): void
    {
        for ($i = 0; $i < 28; $i++) {
            $this->db->put(self::USER, 'bcc_jwt_denylist', ['h' . $i => 1900000000]);
        }
        $this->db->put(self::USER, 'bcc_token_version', 6);

        $state = TokenStateRepository::read(self::USER);

        self::assertSame(6, $state['tv'] ?? null);
        self::assertCount(28, $state['denylist'] ?? []);
    }

    /**
     * ⚠ The pre-flush trap: query() bails BEFORE flush(), so last_result
     * still holds an earlier query's rows. Trusting them would answer
     * someone else's state, or "never revoked".
     */
    public function testAQueryThatReturnsFalseWithStaleRowsIsNull(): void
    {
        $this->db->last_result = [(object) ['meta_key' => 'bcc_token_version', 'meta_value' => '0']];
        $this->db->mode = 'false_early';

        self::assertNull(TokenStateRepository::read(self::USER));
    }

    public function testADriverErrorIsNull(): void
    {
        $this->db->put(self::USER, 'bcc_token_version', 5);
        $this->db->mode = 'error';

        self::assertNull(TokenStateRepository::read(self::USER));
    }

    public function testAnErrorBesideRowsIsNull(): void
    {
        $this->db->put(self::USER, 'bcc_token_version', 5);
        $this->db->mode = 'error_rows';

        self::assertNull(TokenStateRepository::read(self::USER));
    }

    /** An unrelated earlier failure in the request must not fail this read. */
    public function testAnEarlierErrorDoesNotFailTheRead(): void
    {
        $this->db->put(self::USER, 'bcc_token_version', 5);
        $this->db->last_error = 'an earlier query failed';

        self::assertSame(5, TokenStateRepository::read(self::USER)['tv'] ?? null);
    }
}
