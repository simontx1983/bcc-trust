<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\PageDiscoveryRepository;
use BCC\Trust\Core\Repositories\QuietReads;
use BCC\Trust\Core\Support\MemberSearchCandidates;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\WpdbFailedStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A failed search read is reported by our own line, and what somebody typed
 * is in no line: not in WordPress's (it is off for that statement) and not in
 * the database's sentence (cut at its first quotation mark).
 *
 * The $wpdb double fails the way the real one does, see
 * tests/Support/WpdbFailedStatement.php; the first test proves that it writes
 * the statement when nobody switches that off.
 */
#[CoversClass(QuietReads::class)]
#[CoversClass(MemberSearchCandidates::class)]
#[CoversClass(PageDiscoveryRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FailedSearchReadKeepsTypedTextOutTest extends TestCase
{
    private const TYPED = 'zebrafinch';

    private FailedSearchReadWpdb $wpdb;

    private string $logFile = '';
    private string $prevLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        eval('namespace BCC\\Core\\Log; final class Logger { public static function error(string $m, array $c = []): void { \\error_log("own line: " . $m . " " . json_encode($c)); } }');
        eval('namespace BCC\\Core\\DB; final class DB { public static function table(string $name): string { return "wp_bcc_" . $name; } }');
        eval(<<<'PHP'
            /** As WP_User_Query does it: the hook, the statement, its column. */
            function get_users(array $args = []): array
            {
                $query = new class { public string $request = ''; };
                foreach ($GLOBALS['__hooks'] ?? [] as $cb) {
                    $cb($query);
                }
                $query->request = isset($args['search'])
                    ? "SELECT ID FROM wp_users WHERE display_name LIKE '%" . trim($args['search'], '*') . "%'"
                    : "SELECT ID FROM wp_users JOIN wp_usermeta WHERE meta_value LIKE '%" . $args['meta_value'] . "%'";
                $GLOBALS['wpdb']->query($query->request);

                return array_map(static fn (object $row): string => (string) $row->ID, $GLOBALS['wpdb']->last_result);
            }
            function add_action(string $hook, callable $cb): bool { $GLOBALS['__hooks'][] = $cb; return true; }
            function remove_action(string $hook, callable $cb): bool { $GLOBALS['__hooks'] = []; return true; }
            PHP);
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        require_once CoreSibling::require('src/Repositories/PeepSoPagePrivacy.php');

        $this->wpdb      = new FailedSearchReadWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'bcc-read-log');
        $this->prevLog = (string) ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->prevLog);
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->logFile);
    }

    /** Neither what was typed nor any part of a statement. */
    private static function assertSaysNothingTyped(string $text): void
    {
        self::assertStringNotContainsStringIgnoringCase(self::TYPED, $text);
        self::assertStringNotContainsString('SELECT', $text);
        self::assertStringNotContainsString('WordPress database error', $text);
    }

    /** One own line that names the read and the database's reason, nothing typed, and the setting is back. */
    private function assertReportedOnce(string $names): void
    {
        $logged = $this->logged();
        self::assertSame(1, substr_count($logged, 'own line: '), $logged);
        self::assertStringContainsString($names, $logged);
        self::assertStringContainsString('You have an error in your SQL syntax', $logged);
        self::assertSaysNothingTyped($logged);
        self::assertSaysNothingTyped($this->wpdb->last_error);
        self::assertFalse($this->wpdb->suppress_errors, 'the setting must be restored');
    }

    public function testTheDoubleWritesTheStatementWhenNobodySwitchesItOff(): void
    {
        $this->wpdb->failsOn = 'SELECT';

        self::assertFalse($this->wpdb->query("SELECT '" . self::TYPED . "'"));

        self::assertStringContainsString('WordPress database error', $this->logged());
        self::assertStringContainsString(self::TYPED, $this->logged());
    }

    /** @return iterable<string, array{string, string}> what fails, and the step our line names */
    public static function memberLookups(): iterable
    {
        yield 'by name'   => ['display_name LIKE', 'ids: display name lookup'];
        yield 'by handle' => ['meta_value LIKE', 'ids: handle lookup'];
    }

    #[DataProvider('memberLookups')]
    public function testAFailedMemberLookupIsReportedAndAnswersNobody(string $failsOn, string $step): void
    {
        $this->wpdb->failsOn = $failsOn;

        self::assertSame([], MemberSearchCandidates::ids(self::TYPED));

        $this->assertReportedOnce($step);
        self::assertCount(2, $this->wpdb->sent, 'both lookups were made');
    }

    #[DataProvider('memberLookups')]
    public function testAFailedMemberLookupIsRaisedWhenTheCallerAsks(string $failsOn, string $step): void
    {
        $this->wpdb->failsOn = $failsOn;

        try {
            MemberSearchCandidates::ids(self::TYPED, 10, true);
            self::fail('a failed lookup must be raised');
        } catch (RepositoryReadFailure $e) {
            // bcc-search writes this message to its own log line.
            self::assertStringContainsString($step, $e->getMessage());
            self::assertSaysNothingTyped($e->getMessage());
        }

        $this->assertReportedOnce($step);
    }

    /** @return iterable<string, array{string, string, string}> which list, what fails, and what our line names */
    public static function lists(): iterable
    {
        yield 'the list, its total'     => ['queryFromReadModel', 'COUNT(', 'read-model count'];
        yield 'the list, its pages'     => ['queryFromReadModel', 'OFFSET', 'read-model rows'];
        yield 'the fallback, its total' => ['queryFromPostsTable', 'COUNT(', 'discovery count'];
        yield 'the fallback, its pages' => ['queryFromPostsTable', 'OFFSET', 'discovery rows'];
    }

    #[DataProvider('lists')]
    public function testAFailedListReadIsReportedAndAnswersNoPages(string $list, string $failsOn, string $names): void
    {
        $this->wpdb->failsOn = $failsOn;

        $result = PageDiscoveryRepository::$list([], 'newest', false, '', 0.0, false, 0, 12, 1, self::TYPED);

        self::assertSame([], $result['rows']);
        self::assertStringContainsString(self::TYPED, (string) end($this->wpdb->sent), 'the read that failed held the text');
        $this->assertReportedOnce($names);
    }

    public function testNothingIsReportedWhenTheReadsWork(): void
    {
        MemberSearchCandidates::ids(self::TYPED);
        MemberSearchCandidates::ids(self::TYPED, 10, true);
        PageDiscoveryRepository::queryFromReadModel([], 'newest', false, '', 0.0, false, 0, 12, 1, self::TYPED);
        PageDiscoveryRepository::queryFromPostsTable([], 'newest', false, '', 0.0, false, 0, 12, 1, self::TYPED);

        self::assertSame('', $this->logged());
        self::assertCount(8, $this->wpdb->sent, 'two lookups twice, and a total and its pages for each list');
    }

    /** @return iterable<string, array{string, string}> the database's sentence, and what is kept of it */
    public static function sentences(): iterable
    {
        yield 'lost connection'  => ['MySQL server has gone away', 'MySQL server has gone away'];
        yield 'quoted'           => ["Unknown column 'zebrafinch' in 'WHERE'", 'Unknown column ...'];
        yield 'double quotes'    => ['syntax error near "zebrafinch"', 'syntax error near ...'];
        yield 'backquotes'       => ['No such index `zebrafinch`', 'No such index ...'];
        yield 'apostrophe in it' => ["near 'zebrafinch's nest' at line 1", 'near ...'];
        yield "Can't, whole"     => [
            "Can't find FULLTEXT index matching the column list",
            "Can't find FULLTEXT index matching the column list",
        ];
        yield "Can't, quoted"    => ["Can't find 'zebrafinch's nest'", "Can't find ..."];
        yield "n't in the quote" => ["Table 'didn't zebrafinch' doesn't exist", 'Table ...'];
        yield 'a quoted t'       => ["Unknown column 't' in 'zebrafinch'", 'Unknown column ...'];
        yield 'quote after an n' => ["Unknown column'zebrafinch'", 'Unknown column...'];
        yield 'and a t'          => ["Unknown column'tzebrafinch'", 'Unknown column...'];
        yield 'starts quoted'    => ["'zebrafinch' is not allowed", '...'];
    }

    #[DataProvider('sentences')]
    public function testTheDatabasesSentenceIsKeptUpToItsFirstQuotationMark(string $sentence, string $kept): void
    {
        $this->wpdb->failsOn   = 'SELECT';
        $this->wpdb->failsWith = $sentence;

        self::assertNull(QuietReads::rows('SELECT 1'));
        self::assertSame($kept, $this->wpdb->last_error);
    }

    public function testTheSettingIsPutBackToWhatItWas(): void
    {
        foreach ([true, false] as $before) {
            $this->wpdb->suppress_errors = $before;
            QuietReads::rows('SELECT 1');
            self::assertSame($before, $this->wpdb->suppress_errors);

            try {
                QuietReads::run(static fn () => throw new \LogicException('a filter threw'));
                self::fail('the exception must come through');
            } catch (\LogicException) {
                self::assertSame($before, $this->wpdb->suppress_errors, 'after an exception');
            }
        }
    }

    /** A statement that never ran: wpdb answers false, sets no error and keeps the last rows. */
    public function testRowsOfAnEarlierStatementAreNoAnswer(): void
    {
        $this->wpdb->last_error  = 'an older failure';
        $this->wpdb->last_result = [(object) ['ID' => '4242']];
        $this->wpdb->bails       = true;

        self::assertNull(QuietReads::rows('SELECT 1'));
        self::assertSame('', $this->wpdb->last_error, 'an older failure is not this one');

        $this->wpdb->bails = false;
        self::assertSame([], QuietReads::rows('SELECT 1'), 'no rows is an answer');
    }
}

/** Answers every total with 1 and every other statement with no rows. */
final class FailedSearchReadWpdb
{
    use WpdbFailedStatement;

    public string $prefix     = 'wp_';
    public string $posts      = 'wp_posts';
    public string $postmeta   = 'wp_postmeta';
    public string $users      = 'wp_users';
    public string $usermeta   = 'wp_usermeta';
    public string $last_error = '';
    public string $last_query = '';
    public int $num_queries   = 0;
    public bool $bails        = false;

    /** @var list<object> */
    public array $last_result = [];

    /** @var list<string> */
    public array $sent = [];

    /** @param mixed ...$args */
    public function prepare(string $sql, ...$args): string
    {
        return vsprintf(str_replace(['%s', '%f'], ["'%s'", '%F'], $sql), $args);
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function remove_placeholder_escape(string $sql): string
    {
        return $sql;
    }

    public function query(string $sql): int|false
    {
        if ($this->bails) {
            return false;
        }
        $this->sent[] = $sql;
        $this->num_queries++;
        $this->last_query = $sql;
        $this->last_error = '';
        if ($this->statementFails($sql)) {
            return false;
        }
        $this->last_result = str_contains($sql, 'COUNT(') ? [(object) ['n' => '1']] : [];

        return count($this->last_result);
    }
}
